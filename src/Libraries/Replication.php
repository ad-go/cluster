<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Authentication\NodeAuthenticator;
use CI4Cluster\Cluster;
use CI4Cluster\Config\Cluster as ClusterConfig;
use CI4Cluster\Exceptions\ClusterException;
use CI4Cluster\Exceptions\NodeStoppedException;
use CI4Cluster\Exceptions\NotConnectedException;
use CI4Cluster\Exceptions\SnapshotNeededException;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use CurlHandle;
use Throwable;

/**
 * Moving the log between nodes.
 */
class Replication
{
    public function __construct(private readonly Cluster $cluster)
    {
    }

    /**
     * Primary side: sends one replica everything it is missing.
     *
     * @throws Throwable when it could not be brought up to date
     */
    public function push(string $peerName): ?int
    {
        $result = $this->pushAll([$peerName])[$peerName] ?? null;

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    /**
     * Sends several replicas what they miss, all at the same time.
     *
     * With $enough it returns as soon as that many of them have everything up
     * to $target, without waiting for the others: a slow or silent node then
     * costs nothing. Those left behind get the rest from the next cycle.
     *
     * @param list<string> $names
     *
     * @return array<string, int|Throwable> position reached, or what went wrong (nothing for those not waited for)
     */
    public function pushAll(array $names, ?int $target = null, int $enough = 0): array
    {
        $state = $this->cluster->state();

        if ($state['role'] !== 'primary' || $names === []) {
            return [];
        }

        $start   = time();
        $reached = 0;
        $jobs    = $results = $first = [];

        foreach ($names as $name) {
            $peer        = $this->cluster->peer($name);
            $without     = $peer['url'] === ClusterConfig::NAT ? $this->cluster->connector->mailbox()->excluded($name) : [];
            $jobs[$name] = ['peer' => $peer, 'acked' => (int) $peer['acked_seq'], 'step' => 'apply', 'probed' => false, 'why' => null, 'rounds' => 0, 'without' => $without];
        }

        $finish = static function (string $name, int|Throwable $result) use (&$jobs, &$results, &$reached, $target): void {
            $results[$name] = $result;
            unset($jobs[$name]);
            $reached += is_int($result) && $target !== null && $result >= $target ? 1 : 0;
        };
        $next = function (string $name) use (&$jobs, $finish): ?array {
            try {
                return [$jobs[$name]['peer'], ...$this->step($jobs[$name])];
            } catch (Throwable $e) {
                $finish($name, $e);

                return null;
            }
        };

        foreach ($names as $name) {
            if (($request = $next($name)) !== null) {
                $first[$name] = $request;
            }
        }

        $this->stream($first, function (string $name, array|Throwable $reply) use (&$jobs, &$reached, $finish, $next, $state, $enough) {
            try {
                if ($reply instanceof Throwable) {
                    throw $reply;
                }

                if ($this->advance($jobs[$name], $reply, $state['epoch'])) {
                    $finish($name, $jobs[$name]['acked']);
                } elseif (++$jobs[$name]['rounds'] >= 1000) {
                    $finish($name, new ClusterException('Too far behind for one run.'));
                }
            } catch (Throwable $e) {
                $finish($name, $e);
            }

            if ($enough > 0 && $reached >= $enough) {
                return false;
            }

            return isset($jobs[$name]) ? $next($name) : null;
        });

        foreach ($results as $name => $result) {
            // contact_at is the time before sending: the lease must never outlive what the replica saw
            $this->cluster->updatePeer($name, $result instanceof Throwable
                ? ['last_error' => $result->getMessage()]
                : ['acked_seq' => $result, 'contact_at' => $start, 'last_error' => null, 'last_sync_at' => Time::now('UTC')->toDateTimeString()]);

            if ($result instanceof Throwable) {
                log_message('warning', 'cluster: push to {peer} failed: {message}', ['peer' => $name, 'message' => $result->getMessage()]);
            }
        }

        return $results;
    }

    /** The next thing to send to one replica: [route, data] */
    private function step(array &$job): array
    {
        if ($job['step'] === 'apply') {
            try {
                return ['cluster/apply', $this->batch($job['acked'], $job['without'])];
            } catch (SnapshotNeededException $e) {
                // Our note may be old: first ask where the replica really is
                $job['why']  = $e;
                $job['step'] = $job['probed'] ? 'snapshot' : 'status';
            }
        }

        return match ($job['step']) {
            'status'   => ['cluster/status', []],
            'snapshot' => ['cluster/apply', $this->envelope() + ['needSnapshot' => true]],
            'diverged' => ['cluster/apply', $this->envelope() + ['diverged' => true]],
        };
    }

    /** Handles one reply; true when the replica is up to date */
    private function advance(array &$job, array $reply, int $epoch): bool
    {
        if ($job['step'] === 'status') {
            [$job['acked'], $job['probed'], $job['step']] = [(int) ($reply['head'] ?? 0), true, 'apply'];

            return false;
        }

        $status = (string) ($reply['status'] ?? 'unknown');

        if ($job['step'] !== 'apply') {
            throw $job['why']; // the replica has been told
        }

        if ($status === 'stale-epoch' && (int) $reply['epoch'] > $epoch) {
            // Someone was promoted while we were away
            $this->cluster->setState(['role' => 'replica', 'epoch' => (int) $reply['epoch'], 'primary_name' => (string) ($reply['primary'] ?? '')]);

            throw new ClusterException('A newer primary exists; this node is now a replica.');
        }

        if ($status !== 'ok' && $status !== 'gap') {
            throw new ClusterException('Replica refused: ' . $status);
        }

        $job['acked'] = (int) $reply['head'];
        $head         = $this->cluster->state()['head'];

        if ($job['acked'] > $head) {
            [$job['step'], $job['why']] = ['diverged', new ClusterException('Replica diverged: it has entries this node does not have.')];

            return false;
        }

        return $status === 'ok' && $job['acked'] >= $head;
    }

    /** Tells a replica that its data is not the cluster's */
    public function evict(array $peer): void
    {
        $this->send($peer, 'cluster/apply', $this->envelope() + ['diverged' => true, 'manual' => true]);
    }

    /**
     * The entries after $after, with what the receiver needs to verify them.
     *
     * @param list<string> $without tables the receiver does not follow: it gets the entries, not the rows in them
     */
    public function batch(int $after, array $without = []): array
    {
        $state    = $this->cluster->state();
        $previous = $after > 0 ? $this->entry($after) : null;

        if ($after > 0 && $after <= $state['head'] && $previous === null) {
            throw new SnapshotNeededException('needs a full copy: the log no longer has entry ' . $after);
        }

        $entries = $this->cluster->log()->where('seq >', $after)->orderBy('seq')
            ->limit($this->cluster->config->batchSize)->get()->getResultArray();

        if ($entries !== [] && (int) $entries[0]['seq'] !== $after + 1) {
            throw new SnapshotNeededException('needs a full copy: the log was pruned');
        }

        foreach ($entries as $i => $entry) {
            if (Cluster::skips($without, (string) $entry['tbl']) && ! in_array($entry['op'], ['define', 'drop', 'alter'], true)) {
                $entries[$i]['payload'] = null;
            }
        }

        // Hosting often limits the size of a request: count bytes too
        $bytes = 0;

        // A structure change is sent alone
        foreach ($entries as $i => $entry) {
            if (in_array($entry['op'], ['define', 'drop', 'alter'], true)) {
                $entries = array_slice($entries, 0, max(1, $i));
                break;
            }
        }

        foreach ($entries as $i => $entry) {
            $bytes += strlen((string) $entry['payload']) + 300;

            if ($i > 0 && $bytes > $this->cluster->config->batchBytes) {
                $entries = array_slice($entries, 0, $i);
                break;
            }
        }

        return $this->envelope() + [
            'head'      => $state['head'],
            'prevHash'  => (string) ($previous['hash'] ?? ''),
            'prevSeq'   => $after,
            'prevEpoch' => $previous === null ? 0 : (int) $previous['epoch'],
            'entries'   => $entries,
        ];
    }

    private function envelope(): array
    {
        return ['from' => $this->cluster->nodeName(), 'epoch' => $this->cluster->state()['epoch']];
    }

    /**
     * Hash of a log entry, chained to the one before it.
     */
    public function chain(string $previous, array $entry): string
    {
        return hash('sha256', json_encode([
            $previous, (int) $entry['seq'], (int) $entry['epoch'], $entry['tbl'], $entry['op'],
            $entry['pk'], (string) $entry['pk_value'], $entry['payload'],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Replica side: verifies and applies a batch, atomically.
     *
     * @return array{status: string, head: int, epoch: int, primary: string}
     */
    public function receive(array $batch): array
    {
        // A structure change travels alone and is made before the transaction
        // that records it: such statements end any open transaction
        $first = $batch['entries'][0] ?? null;
        $lock  = null;

        if ($first !== null && in_array($first['op'], ['define', 'drop', 'alter'], true)) {
            $lock = $this->cluster->structureLock(false);

            // A full copy is changing the tables right now: the primary sends this again
            if ($lock === null) {
                $reply = $this->take(['entries' => []] + $batch);

                return ['status' => $reply['status'] === 'ok' ? 'loading' : $reply['status']] + $reply;
            }

            $state = $this->cluster->state();

            if ($this->follows($batch, $state)) {
                $this->cluster->capture->restructure($first);
            }
        }

        try {
            return $this->take($batch);
        } catch (SnapshotNeededException $e) {
            // The tables here are not those the log is about
            log_message('error', 'cluster: {message}; taking a full copy', ['message' => $e->getMessage()]);

            return $this->take(['entries' => [], 'needSnapshot' => true] + $batch);
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }
    }

    /**
     * May the structure change that opens this batch be made here? It cannot be
     * undone, so everything take() would refuse the batch for is looked at first.
     */
    private function follows(array $batch, array $state): bool
    {
        $epoch = (int) $batch['epoch'];

        if ((int) $batch['entries'][0]['seq'] !== $state['head'] + 1 || (int) $batch['prevSeq'] !== $state['head']
            || $epoch < $state['epoch'] || in_array($state['sync'], ['loading', 'broken'], true)
            || ! empty($batch['diverged']) || ! empty($batch['needSnapshot'])) {
            return false;
        }

        // An epoch has one owner
        if ($epoch === $state['epoch'] && ($state['role'] !== 'replica' || ($state['primary_name'] !== '' && $state['primary_name'] !== $batch['from']))) {
            return false;
        }

        if ($this->cluster->capture->pending()) {
            return false;
        }

        $mine = $state['head'] > 0 ? $this->entry($state['head']) : null;

        return $mine === null || ((int) $mine['epoch'] === (int) $batch['prevEpoch'] && (string) $mine['hash'] === $batch['prevHash']);
    }

    private function take(array $batch): array
    {
        return $this->cluster->transaction(function () use ($batch): array {
            $state = $this->cluster->state();
            $epoch = (int) $batch['epoch'];
            $reply = static fn (string $status, array $state): array => [
                'status' => $status, 'head' => $state['head'], 'epoch' => $state['epoch'], 'primary' => $state['primary_name'],
            ];
            // What this node has and the primary does not was written under an
            // older epoch: leftovers of a former primary, never confirmed by a
            // majority (a primary elected since would have them). Those may go.
            // Anything else (a primary restored from a backup, data that differs
            // although the logs agree) is for the administrator to decide.
            $mine      = $state['head'] > 0 ? (int) ($this->entry($state['head'])['epoch'] ?? 0) : 0;
            $leftovers = $this->cluster->config->autoResync && empty($batch['manual']) && $mine < $epoch;

            $broken = function (array $state) use ($reply, $leftovers): array {
                $sync = $leftovers && $state['sync'] !== 'broken' ? 'copy' : 'broken';

                if ($state['sync'] !== $sync) {
                    $this->cluster->setState(['sync' => $sync]);
                    log_message('critical', 'cluster: this node has diverged from the primary ({what})', ['what' => $sync === 'copy' ? 'taking a fresh copy' : 'resync it']);
                    Events::trigger('cluster.diverged', $sync === 'copy');
                }

                if ($sync === 'copy') {
                    $this->cluster->ensureResync();
                }

                return $reply('diverged', $state);
            };

            if ($epoch < $state['epoch']) {
                return $reply('stale-epoch', $state);
            }

            // An epoch has one owner
            if ($epoch === $state['epoch'] && ($state['role'] === 'primary'
                || ($state['primary_name'] !== '' && $state['primary_name'] !== $batch['from']))) {
                return $reply('two-primaries', $state);
            }

            $this->cluster->setState(['leader_seen' => time()]);

            if ($state['role'] !== 'replica' || $epoch > $state['epoch'] || $state['primary_name'] !== $batch['from']) {
                $this->cluster->setState(['role' => 'replica', 'epoch' => $epoch, 'primary_name' => $batch['from']]);
                $state = $this->cluster->state();
            }

            // In the middle of a full copy: nothing can be applied yet
            if ($state['sync'] === 'loading') {
                return $reply('loading', $state);
            }

            // Only a full copy repairs a broken replica
            if (! empty($batch['diverged']) || $state['sync'] === 'broken') {
                return $broken($state);
            }

            // Rows written here while this node was the primary and never logged:
            // the tables are not what the log says. Like other leftovers of a
            // former primary, they are replaced by a full copy.
            if ($this->cluster->capture->pending()) {
                if ($state['sync'] !== 'copy') {
                    $sync = $this->cluster->config->autoResync ? 'copy' : 'broken';
                    $this->cluster->setState(['sync' => $sync]);
                    log_message('critical', 'cluster: this node has changes it made as primary that never reached the log ({what})', ['what' => $sync === 'copy' ? 'taking a fresh copy' : 'resync it']);
                    Events::trigger('cluster.diverged', $sync === 'copy');
                }

                if ($this->cluster->state()['sync'] === 'copy') {
                    $this->cluster->ensureResync();
                }

                return $reply('diverged', $state);
            }

            if (! empty($batch['needSnapshot'])) {
                $this->cluster->setState(['sync' => 'copy']);
                $this->cluster->ensureResync();

                return $reply('snapshot', $state);
            }

            $previous = (int) $batch['prevSeq'];

            if ($previous > $state['head']) {
                if ($state['sync'] !== 'copy') {
                    $this->cluster->setState(['sync' => 'behind']);
                }

                return $reply('gap', $state);
            }

            if ($previous > 0 && ($mine = $this->entry($previous)) !== null
                && ((int) $mine['epoch'] !== (int) $batch['prevEpoch'] || (string) $mine['hash'] !== $batch['prevHash'])) {
                return $broken($state);
            }

            $expected = $previous + 1;
            $new      = [];

            foreach ($batch['entries'] as $entry) {
                $seq = (int) $entry['seq'];

                if ($seq !== $expected++) {
                    throw new ClusterException('Batch is not contiguous.');
                }

                // Entries we already have come first: all are checked before any change
                if ($seq <= $state['head']) {
                    $mine = $this->entry($seq);

                    if ($mine !== null && (string) $mine['hash'] !== (string) $entry['hash']) {
                        return $broken($state);
                    }

                    continue;
                }

                $new[] = $entry;
            }

            if ($new !== []) {
                $this->cluster->capture->applying(function () use ($new): void {
                    $db       = $this->cluster->connection();
                    $parents = $this->cluster->tableRule() === [] ? [] : $this->cluster->capture->schema()['parents'];

                    foreach ($new as $entry) {
                        // Its parent row may be in a table this node does not follow
                        $orphan = $entry['op'] !== 'delete' && array_filter($parents[$entry['tbl']] ?? [], $this->cluster->excludes(...)) !== [];

                        if ($orphan) {
                            $db->disableForeignKeyChecks();
                        }

                        try {
                            $this->apply($entry);
                        } finally {
                            if ($orphan) {
                                $db->enableForeignKeyChecks();
                            }
                        }
                    }
                });
            }

            if ($new !== []) {
                $this->store($new);
                $state['head'] = (int) end($new)['seq'];
                $this->cluster->setState(['head' => $state['head']]);
            }

            $this->cluster->setState(['sync' => $state['head'] >= (int) $batch['head'] ? 'ok' : 'behind']);

            return $reply('ok', $state);
        });
    }

    /**
     * Adds entries received from the primary to the local log.
     *
     * @param list<array> $entries
     */
    public function store(array $entries): void
    {
        $columns = array_flip(['seq', 'epoch', 'tbl', 'op', 'pk', 'pk_value', 'payload', 'created_at', 'hash']);
        $this->cluster->log()->insertBatch(array_map(static fn (array $e): array => array_intersect_key($e, $columns), $entries));
    }

    public function entry(int $seq): ?array
    {
        return $this->cluster->row('cluster_log', 'seq', $seq);
    }

    /**
     * Keeps the newest logKeep entries (at least one, the chain goes on from it),
     * and those a replica will ask for after the copy it is taking now.
     */
    public function prune(): int
    {
        $keep = $this->cluster->config->logKeep;

        if ($keep <= 0) {
            return 0;
        }

        $last = $this->cluster->state()['head'] - $keep;
        $copy = $this->cluster->snapshot->position();

        $this->cluster->log()->where('seq <=', $copy === null ? $last : min($last, $copy - 1))->delete();

        return $this->cluster->connection()->affectedRows();
    }

    private function apply(array $entry): void
    {
        // Made already, before the transaction
        if (in_array($entry['op'], ['define', 'drop', 'alter'], true)) {
            return;
        }

        $info = $this->cluster->capture->schema()['tables'][$entry['tbl']] ?? null;

        // A row of a table that is about to be defined again: its rows follow the definition
        if ($info === null || implode(',', $info['keys']) !== $entry['pk']) {
            return;
        }

        $db      = $this->cluster->connection();
        $payload = $entry['payload'] === null ? null : json_decode($entry['payload'], true, 512, JSON_THROW_ON_ERROR);

        // Sent when this node did not follow the table
        if ($payload === null && $entry['op'] !== 'delete') {
            throw new SnapshotNeededException("the rows of {$entry['tbl']} were not sent");
        }

        if ($entry['op'] === 'rows') {
            $this->makeRoom($entry['tbl'], $info, $payload['row'] === null ? [] : $this->decodeRow($payload['row']));
            $this->cluster->capture->setCount($entry['tbl'], (string) $entry['pk_value'], (int) $payload['n'], $payload['row'] === null ? null : $this->decodeRow($payload['row']));

            return;
        }

        $key   = array_combine($info['keys'], explode(Capture::SEPARATOR, (string) $entry['pk_value'], count($info['keys'])));
        $where = static fn () => $db->table($entry['tbl'])->where($key);

        if ($entry['op'] === 'delete') {
            $where()->delete();

            return;
        }

        $row = $this->decodeRow($payload);

        // The definition always comes before the rows. Leaving a column out would lose data without a sign
        if (($unknown = array_diff_key($row, array_flip($info['fields']))) !== []) {
            throw new SnapshotNeededException("{$entry['tbl']} has no column " . implode(', ', array_keys($unknown)) . ' here');
        }

        $this->makeRoom($entry['tbl'], $info, $row, $key);
        $row = $this->cluster->capture->writable($entry['tbl'], $row);

        if ($where()->countAllResults() > 0) {
            $where()->update($row);
        } else {
            $db->table($entry['tbl'])->insert($row);
        }
    }

    /**
     * Rows arrive one by one, as they are at the end of a transaction of the
     * primary: a unique value this row has now may still be here on the row that
     * had it before (two rows that exchange their values). That row has changed
     * or is gone on the primary, so a later entry brings it back, or not.
     *
     * @param array<string, mixed> $key the primary key of the row itself
     */
    private function makeRoom(string $table, array $info, array $row, array $key = []): void
    {
        $db = $this->cluster->connection();

        foreach ($info['unique'] as $columns) {
            $values = array_intersect_key($row, array_flip($columns));

            // NULL is never a duplicate
            if (count($values) < count($columns) || in_array(null, $values, true)) {
                continue;
            }

            $holders = $db->table($table)->select($info['keys'] === [] ? $columns : $info['keys'])->where($values)->get()->getResultArray();

            foreach ($holders as $holder) {
                if ($key !== [] && array_map(strval(...), array_replace($key, $holder)) === array_map(strval(...), $key)) {
                    continue;
                }

                // Its children stay: only the row itself is on its way
                $db->disableForeignKeyChecks();

                try {
                    $db->table($table)->where($holder)->delete();
                } finally {
                    $db->enableForeignKeyChecks();
                }
            }
        }
    }

    public function encodeRow(array $row): array
    {
        return array_map(
            static fn ($v) => is_string($v) && ! mb_check_encoding($v, 'UTF-8') ? ['$b64' => base64_encode($v)] : $v,
            $row,
        );
    }

    public function decodeRow(array $row): array
    {
        return array_map(static fn ($v) => is_array($v) ? base64_decode($v['$b64'], true) : $v, $row);
    }

    /**
     * POST to a peer, authenticated as this node.
     */
    public function send(array $peer, string $path, array $data): array
    {
        $reply = $this->sendAll([[$peer, $path, $data]])[0];

        return $reply instanceof Throwable ? throw $reply : $reply;
    }

    /**
     * Several of them at once.
     *
     * @param array<int|string, array{0: array, 1: string, 2: array}> $requests peer, route, data
     *
     * @return array<int|string, array|Throwable>
     */
    public function sendAll(array $requests): array
    {
        $replies = [];
        $this->stream($requests, static function (int|string $key, array|Throwable $reply) use (&$replies) {
            $replies[$key] = $reply;

            return null;
        });

        return $replies;
    }

    /**
     * Requests in parallel, each answer handled as it arrives.
     *
     * @param array<int|string, array{0: array, 1: string, 2: array}> $requests peer, route, data
     * @param callable(int|string, array|Throwable): (array|false|null) $onReply returns the next request for
     *                                                                           the same key, null for none, or false to stop waiting for all the others
     */
    public function stream(array $requests, callable $onReply): void
    {
        if ($requests !== []) {
            $this->cluster->keepConnection();
        }

        $multi   = curl_multi_init();
        $mailbox = $this->cluster->connector->mailbox();
        $active  = []; // over HTTP
        $posted  = []; // for nodes behind a NAT
        $ready   = [];

        $add = function (int|string $key, array $request) use ($multi, $mailbox, &$active, &$posted, &$ready): void {
            [$peer, $path, $data] = $request;

            if ($peer['url'] === ClusterConfig::NAT) {
                if (! $mailbox->connected($peer['name'])) {
                    $ready[] = [$key, new NotConnectedException("{$peer['name']}: not connected")];

                    return;
                }

                [$body, $headers] = $this->message($peer['name'], $data);
                $posted[]         = [$key, $peer['name'], $mailbox->put($peer['name'], $path, $body, $headers), microtime(true) + $this->cluster->config->timeout];

                return;
            }

            $curl = $this->request($peer, $path, $data, $this->cluster->config->timeout);
            curl_multi_add_handle($multi, $curl);
            $active[spl_object_id($curl)] = [$key, $curl, $peer['name']];
        };

        foreach ($requests as $key => $request) {
            $add($key, $request);
        }

        while ($active !== [] || $posted !== [] || $ready !== []) {
            if ($active !== [] && curl_multi_exec($multi, $running) !== CURLM_OK) {
                break;
            }

            while ($active !== [] && $info = curl_multi_info_read($multi)) {
                $curl           = $info['handle'];
                [$key, , $name] = $active[spl_object_id($curl)];
                unset($active[spl_object_id($curl)]);
                $ready[] = [$key, $this->result($name, (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($curl), curl_error($curl))];
                curl_multi_remove_handle($multi, $curl);
            }

            foreach ($posted as $i => [$key, $name, $id, $until]) {
                $reply = $mailbox->reply($name, $id);

                if ($reply === null && microtime(true) < $until) {
                    continue;
                }

                unset($posted[$i]);
                $mailbox->forget($name, $id);
                $ready[] = [$key, $reply === null ? new ClusterException("{$name}: no answer") : $this->result($name, $reply['code'], $reply['body'], '')];
            }

            if ($ready === []) {
                if ($active === []) {
                    usleep(10_000);
                } elseif (curl_multi_select($multi, $posted === [] ? 1.0 : 0.01) === -1) {
                    usleep(1000);
                }

                continue;
            }

            $batch = $ready;
            $ready = [];

            foreach ($batch as [$key, $reply]) {
                $next = $onReply($key, $reply);

                if ($next === false) {
                    break 2;
                }

                if (is_array($next)) {
                    $add($key, $next);
                }
            }
        }

        // Not waited for: the node may still receive and apply what was sent
        foreach ($active as [, $curl]) {
            curl_multi_remove_handle($multi, $curl);
        }

        curl_multi_close($multi);
    }

    private function result(string $name, int $code, string $body, string $error): array|ClusterException
    {
        $reply = json_decode($body, true);

        return match (true) {
            $code === 200 && is_array($reply)                       => $reply,
            $code === 503 && ($reply['status'] ?? '') === 'stopped' => new NodeStoppedException("{$name}: stopped"),
            default                                                 => new ClusterException("{$name}: " . ($error ?: 'HTTP ' . $code)),
        };
    }

    /** A request to a node with an address, signed and ready to go */
    public function request(array $peer, string $path, array $data, int $timeout): CurlHandle
    {
        [$body, $headers] = $this->message($peer['name'], $data);
        $curl             = curl_init($peer['url'] . $path);
        curl_setopt_array($curl, [
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $this->cluster->config->connectTimeout,
        ]);

        return $curl;
    }

    /** @return array{0: string, 1: list<string>} body, headers */
    private function message(string $to, array $data): array
    {
        // "to" and "ts" are signed with the body: no replay, no redirection
        $body    = json_encode($data + ['from' => $this->cluster->nodeName(), 'to' => $to, 'ts' => time()], JSON_THROW_ON_ERROR);
        $headers = ['Content-Type: application/json', 'Expect:'];

        if ($this->cluster->config->compress && strlen($body) > 1024 && function_exists('gzencode')) {
            $body    = gzencode($body, 1);
            $headers = ['Content-Type: application/octet-stream', 'Expect:', NodeAuthenticator::ENCODING . ': gzip'];
        }

        // A header of our own: some servers do not pass "Authorization" on to PHP
        $headers[] = NodeAuthenticator::HEADER . ': ' . NodeAuthenticator::header($this->cluster->nodeName(), $body);

        return [$body, $headers];
    }
}
