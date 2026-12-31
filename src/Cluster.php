<?php

declare(strict_types=1);

namespace CI4Cluster;

use CI4Cluster\Config\Cluster as ClusterConfig;
use CI4Cluster\Exceptions\ClusterException;
use CI4Cluster\Exceptions\NotPrimaryException;
use CI4Cluster\Exceptions\QuorumException;
use CI4Cluster\Jobs\ResyncNode;
use CI4Cluster\Jobs\Sync;
use CI4Cluster\Jobs\SyncFiles;
use CI4Cluster\Jobs\SyncTwoWay;
use CI4Cluster\Libraries\Balancer;
use CI4Cluster\Libraries\Capture;
use CI4Cluster\Libraries\TwoWay;
use CI4Cluster\Libraries\Connector;
use CI4Cluster\Libraries\Doctor;
use CI4Cluster\Libraries\Election;
use CI4Cluster\Libraries\Endpoint;
use CI4Cluster\Libraries\Files;
use CI4Cluster\Libraries\Replication;
use CI4Cluster\Libraries\Snapshot;
use CI4Cluster\Libraries\Verifier;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use CodeIgniter\Queue\Enums\Status;
use CodeIgniter\Tasks\Scheduler;
use CodeIgniter\Tasks\TaskRunner;
use Throwable;

/**
 * The cluster: state of this node, replicated writes, periodic work.
 * Use it through service('cluster') or the cluster() helper.
 *
 * Invariants:
 *  - the whole database is replicated, except the tables of the node itself;
 *    triggers note every changed row, however it was written;
 *  - every change takes the next number (head + 1) under the lock on the
 *    log position, so the log has no gaps;
 *  - every entry carries the epoch of the primary that wrote it and a hash
 *    chained to the previous one; a replica accepts entries only if its
 *    history is the sender's;
 *  - a replica that is behind or diverged does not present its data as fresh;
 *  - an epoch has one owner: a node becomes primary only with the votes of a
 *    majority (except promote --force);
 *  - a higher epoch wins: an old primary demotes itself when it sees one;
 *  - a node behind a NAT is only a replica: no vote, no part in a majority;
 *  - a node votes once per epoch, never while it still hears the primary;
 *  - the primary stops writing (leaseSeconds) before a replica may start an
 *    election (electionTimeout), so there is never a second writer.
 */
class Cluster
{
    public readonly Capture $capture;
    public readonly Replication $replication;
    public readonly Election $election;
    public readonly Snapshot $snapshot;
    public readonly Verifier $verifier;
    public readonly Balancer $balancer;
    public readonly Files $files;
    public readonly TwoWay $twoWaySync;
    public readonly Doctor $doctor;
    public readonly Connector $connector;
    public readonly Endpoint $endpoint;

    /** A write query ran in this request: there may be changes to put in the log */
    public static bool $dirty = false;

    private int $depth = 0;

    /** Open transaction() calls: reads of the state must then see the latest row */
    private int $locked = 0;

    public function __construct(
        public readonly ClusterConfig $config,
        private readonly BaseConnection $db,
    ) {
        $this->capture     = new Capture($this);
        $this->replication = new Replication($this);
        $this->election    = new Election($this);
        $this->snapshot    = new Snapshot($this);
        $this->verifier    = new Verifier($this);
        $this->balancer    = new Balancer($this);
        $this->files       = new Files($this);
        $this->twoWaySync  = new TwoWay($this);
        $this->doctor      = new Doctor($this);
        $this->connector   = new Connector($this);
        $this->endpoint    = new Endpoint($this);
    }

    // ------------------------------------------------------------------ state

    public function connection(): BaseConnection
    {
        return $this->db;
    }

    /**
     * @return array{role: string, primary_name: string, epoch: int, head: int, voted_epoch: int, voted_for: string, leader_seen: int, quorum_at: int, tick_at: int, sync: string}
     */
    public function state(): array
    {
        $row = $this->row('cluster_state', 'id', 1);

        if ($row === null) {
            throw new ClusterException('Run: php spark migrate --all (or the install button)');
        }

        foreach (['epoch', 'head', 'voted_epoch', 'leader_seen', 'quorum_at', 'tick_at', 'load_pos'] as $key) {
            $row[$key] = (int) $row[$key];
        }

        return $row;
    }

    /**
     * One row by key. Inside transaction() it is a locking read where the
     * database has them: a plain read could return the row as it was when the
     * caller's own transaction began (MySQL), not as it is now.
     */
    public function row(string $table, string $column, int|string $value): ?array
    {
        $query = $this->db->query(
            'SELECT * FROM ' . $this->db->prefixTable($table) . ' WHERE ' . $this->db->escapeIdentifiers($column) . ' = ?'
            . ($this->locked > 0 && $this->lockingReads() ? ' FOR UPDATE' : ''),
            [$value],
        );

        return $query === false ? null : $query->getRowArray();
    }

    private function lockingReads(): bool
    {
        return in_array($this->db->DBDriver, ['MySQLi', 'Postgre'], true);
    }

    public function setState(array $data): void
    {
        $this->db->table('cluster_state')->where('id', 1)->update($data);

        // The triggers read the role from here
        if (isset($data['role'])) {
            $this->db->table('cluster_mode')->where('id', 1)->update(['role' => $data['role']]);

            // Without triggers a new primary starts from the rows as they are
            if ($data['role'] === 'primary') {
                $this->capture->baseline();
            }
        }
    }

    /**
     * Can this node answer reads with its own data? "fresh": also up to date.
     * A replica is "broken" when its history is not the primary's.
     */
    public function readiness(?array $state = null): string
    {
        $state ??= $this->state();

        if ($state['role'] !== 'replica') {
            return 'fresh';
        }

        // "loading": the tables are being replaced, piece by piece
        if ($state['sync'] === 'broken' || $state['sync'] === 'loading') {
            return 'broken';
        }

        return $state['sync'] === 'ok' && time() - $state['leader_seen'] < $this->config->leaseSeconds ? 'fresh' : 'stale';
    }

    /**
     * For monitoring: can this node do its part right now?
     */
    public function healthy(): bool
    {
        if ($this->config->stopped) {
            return false;
        }

        $state = $this->state();

        return match ($state['role']) {
            'primary' => ! $this->needsQuorum() || time() - $this->quorumAt() < $this->config->leaseSeconds,
            'replica' => $this->readiness($state) === 'fresh',
            default   => false,
        };
    }

    public function isPrimary(): bool
    {
        return $this->state()['role'] === 'primary';
    }

    public function nodeName(): string
    {
        if ($this->config->nodeName === '') {
            throw new ClusterException('Set cluster.nodeName in .env');
        }

        return $this->config->nodeName;
    }

    /** @return array<string, string> name => URL, or "nat" */
    public function nodes(): array
    {
        return $this->parse($this->config->nodes);
    }

    /** @return array<string, string> name => URL, or "nat" */
    public function parse(string $list): array
    {
        $nodes = [];

        foreach (array_filter(array_map(trim(...), explode(',', $list))) as $pair) {
            [$name, $url]       = array_map(trim(...), explode('=', $pair, 2) + [1 => '']);
            $nodes[$name] = $url === ClusterConfig::NAT ? $url : rtrim($url, '/') . '/';
        }

        return $nodes;
    }

    /** @return array<string, string> name => URL of those with an address */
    public function publicNodes(): array
    {
        return array_filter($this->nodes(), static fn (string $url): bool => $url !== ClusterConfig::NAT);
    }

    /** Is the node (this one by default) behind a NAT? */
    public function isNat(?string $name = null): bool
    {
        return ($this->nodes()[$name ?? $this->config->nodeName] ?? '') === ClusterConfig::NAT;
    }

    /**
     * Replicated tables, parents first: every table of the database except
     * those of the node itself (see Capture).
     *
     * @return list<string>
     */
    public function tables(): array
    {
        return $this->capture->tables();
    }

    public function peers(): array
    {
        return $this->db->table('cluster_peers')->orderBy('name')->get()->getResultArray();
    }

    public function peer(string $name): array
    {
        return $this->db->table('cluster_peers')->where('name', $name)->get()->getRowArray()
            ?? throw new ClusterException("Unknown peer: {$name}");
    }

    /**
     * The tables of this node that are synchronised both ways, each with the
     * columns that pair its rows.
     *
     * @return array<string, list<string>>
     */
    public function twoWay(): array
    {
        if (! $this->isNat()) {
            return [];
        }

        $tables = [];

        foreach ($this->config->twoWayTables as $entry) {
            [$table, $columns]    = explode(':', $entry, 2) + [1 => ''];
            $tables[trim($table)] = array_values(array_filter(array_map(trim(...), explode('+', $columns)), static fn (string $c): bool => $c !== ''));
        }

        return $tables;
    }

    /**
     * What a node behind a NAT asks not to be sent: the names in
     * natExcludeTables or, only when that is empty, "+name" for each table in
     * natIncludeTables, the only ones it wants. See skips().
     *
     * @return list<string>
     */
    public function tableRule(): array
    {
        if (! $this->isNat()) {
            return [];
        }

        // The two-way ones do not come through the log. With any of them, a node
        // that names nothing follows nothing: its database is its application's
        $twoWay = array_keys($this->twoWay());

        if ($this->config->natExcludeTables !== []) {
            $rule = [...$this->config->natExcludeTables, ...$twoWay];
        } else {
            $rule = array_map(static fn (string $table): string => '+' . $table, array_diff($this->config->natIncludeTables, $twoWay));

            if ($rule === [] && $twoWay !== []) {
                return ['+'];
            }
        }

        $rule = array_values(array_unique($rule));
        sort($rule);

        return $rule;
    }

    /** Does a rule of tableRule() leave this table out? */
    public static function skips(array $rule, string $table): bool
    {
        if ($rule === []) {
            return false;
        }

        return str_starts_with((string) $rule[0], '+') ? ! in_array('+' . $table, $rule, true) : in_array($table, $rule, true);
    }

    /** Is this a table this node does not follow? Also true of one it does not have yet */
    public function excludes(string $table): bool
    {
        return self::skips($this->tableRule(), $table);
    }

    /**
     * The tables this node, behind a NAT, does not follow, by name.
     *
     * @return list<string>
     */
    public function excludedTables(): array
    {
        $rule = $this->tableRule();

        if ($rule === [] || ! str_starts_with($rule[0], '+')) {
            return $rule;
        }

        $prefix = $this->connection()->getPrefix();
        $tables = [];
        $views  = $this->capture->views();

        foreach ($this->connection()->listTables() ?: [] as $real) {
            $name = substr($real, strlen($prefix));

            if (($prefix === '' || str_starts_with($real, $prefix)) && ! str_starts_with($real, 'sqlite_') && ! isset($views[$real])
                && ! in_array($name, Capture::LOCAL, true) && self::skips($rule, $name)) {
                $tables[] = $name;
            }
        }

        sort($tables);

        return $tables;
    }

    /**
     * The folders this node, behind a NAT, does not follow, from the application
     * folder: those in natExcludeWritable or, only when that is empty, "+folder"
     * for each in natIncludeWritable, the only ones of writable it wants.
     *
     * @return list<string>
     */
    public function excludedFolders(): array
    {
        if (! $this->isNat()) {
            return [];
        }

        // Folders that go both ways are not also taken from the primary
        return [...$this->followedFolders(), ...$this->sharedFolders()];
    }

    /**
     * On a node behind a NAT: the folders under writable that it writes too.
     *
     * @return list<string>
     */
    public function sharedFolders(): array
    {
        if (! $this->isNat()) {
            return [];
        }

        $folders = [];

        foreach ($this->config->twoWayFiles as $folder) {
            $folder = trim(str_replace('\\', '/', $folder), '/ ');
            $folder = str_starts_with($folder, 'writable/') ? substr($folder, strlen('writable/')) : $folder;

            if ($folder !== '' && $folder !== 'writable' && ! str_contains($folder, '..')) {
                $folders[] = 'writable/' . $folder;
            }
        }

        return $folders;
    }

    private function followedFolders(): array
    {
        $only    = $this->config->natExcludeWritable === [];
        $folders = [];

        foreach ($only ? $this->config->natIncludeWritable : $this->config->natExcludeWritable as $folder) {
            $folder = trim(str_replace('\\', '/', $folder), '/ ');
            $folder = str_starts_with($folder, 'writable/') ? substr($folder, strlen('writable/')) : $folder;

            if ($folder !== '' && $folder !== 'writable') {
                $folders[] = ($only ? '+' : '') . 'writable/' . $folder;
            } elseif ($only && $folder === 'writable') {
                return []; // all of it
            }
        }

        // Two-way: the application here is its own; only folders of writable come
        if ($this->twoWay() !== []) {
            if ($only && $folders === [] && array_intersect(array_map(static fn (string $f): string => trim($f, '/ '), $this->config->natIncludeWritable), ['writable']) === []) {
                $folders = ['writable'];
            }

            array_unshift($folders, '!code');
        }

        return $folders;
    }

    /**
     * The tables are changed by one process at a time: by a full copy or by the
     * log. Free again when the returned file is closed; null = taken, only
     * without $wait.
     *
     * @return resource|null
     */
    public function structureLock(bool $wait)
    {
        $lock = fopen($this->directory() . 'structure.lock', 'c');

        if ($lock === false) {
            throw new ClusterException('Cannot write in ' . $this->directory());
        }

        if (flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            return $lock;
        }

        fclose($lock);

        return null;
    }

    /**
     * Before waiting for other nodes: some servers close a connection that is
     * idle for 10 seconds, and what the nodes answered could not be noted.
     */
    public function keepConnection(): void
    {
        $db = $this->connection();

        if ($db->DBDriver === 'MySQLi') {
            $db->query('SET SESSION wait_timeout = GREATEST(@@SESSION.wait_timeout, 600)');
        }
    }

    /** The other nodes that vote: all but those behind a NAT */
    public function voters(): array
    {
        return array_values(array_filter($this->peers(), static fn (array $peer): bool => $peer['url'] !== ClusterConfig::NAT));
    }

    public function updatePeer(string $name, array $data): void
    {
        $this->db->table('cluster_peers')->where('name', $name)->update($data);
    }

    /**
     * Makes the peer list match $nodes (name => URL).
     */
    public function setPeers(array $nodes): void
    {
        $known = array_column($this->peers(), 'name');

        foreach ($nodes as $name => $url) {
            in_array($name, $known, true)
                ? $this->updatePeer($name, ['url' => $url])
                : $this->db->table('cluster_peers')->insert(['name' => $name, 'url' => $url]);
        }

        foreach (array_diff($known, array_keys($nodes)) as $gone) {
            $this->db->table('cluster_peers')->where('name', $gone)->delete();
        }
    }

    /**
     * Takes a node out of the cluster. On the primary: tells every node, the
     * one leaving included, then forgets it here.
     *
     * @return list<string> nodes that could not be told (they must be told again, or removed too)
     */
    public function removeNode(string $name): array
    {
        if (! $this->isPrimary()) {
            throw new NotPrimaryException($this->state()['primary_name']);
        }

        if ($name === $this->nodeName() || ! isset($this->nodes()[$name])) {
            throw new ClusterException("Cannot remove \"{$name}\": it is this node or not a node of the cluster.");
        }

        $missed = [];

        foreach ($this->peers() as $peer) {
            try {
                $this->replication->send($peer, 'cluster/beat', ['remove' => $name]);
            } catch (Throwable) {
                // One behind a NAT is given the list when it connects
                if ($peer['name'] !== $name && $peer['url'] !== ClusterConfig::NAT) {
                    $missed[] = $peer['name'];
                }
            }
        }

        $this->forgetNode($name);

        return $missed;
    }

    /**
     * The primary gives its role to a replica, by a vote in which this node takes
     * part: it agrees only if the replica has everything, and is a replica itself
     * from that moment on. No write is lost and there are never two primaries.
     *
     * @param string $to node name; empty = the first replica that can
     *
     * @return string the new primary
     */
    public function handOver(string $to = ''): string
    {
        if (! $this->isPrimary()) {
            throw new NotPrimaryException($this->state()['primary_name']);
        }

        if ($to !== '' && $this->isNat($to)) {
            throw new ClusterException("{$to} is behind a NAT: it cannot be the primary.");
        }

        $peers = $to === '' ? $this->voters() : [$this->peer($to)];
        usort($peers, static fn (array $a, array $b): int => ($a['last_error'] !== null) <=> ($b['last_error'] !== null));
        $why = '';

        foreach ($peers as $peer) {
            // Visitors go on writing: what comes in between makes the vote fail, so once more
            for ($try = 0; $try < 3; $try++) {
                try {
                    $this->flush($this->config->jobBudget, false);
                    $this->replication->push($peer['name']);
                    $this->replication->send($peer, 'cluster/beat', ['takeover' => true]);
                    $why = "{$peer['name']}: no majority";
                } catch (Throwable $e) {
                    $why = $e->getMessage();
                }

                if (! $this->isPrimary()) {
                    return $peer['name'];
                }
            }
        }

        throw new ClusterException('No replica could take over (' . $why . ').');
    }

    /**
     * This node's part of removeNode(): the node list in .env and the peers
     * lose the node; the node that leaves stops being part of the cluster.
     */
    public function forgetNode(string $name): void
    {
        if ($name === $this->nodeName()) {
            $this->setState(['role' => 'none', 'primary_name' => '']);
            $this->capture->remove();

            return;
        }

        $nodes = $this->nodes();
        unset($nodes[$name]);
        $this->saveNodes($nodes);
    }

    /**
     * Another list of nodes: in .env and in the table of peers.
     *
     * @param array<string, string> $nodes this one included
     */
    public function saveNodes(array $nodes): void
    {
        $value = implode(',', array_map(static fn (string $n, string $url): string => "{$n}={$url}", array_keys($nodes), $nodes));
        $file  = ROOTPATH . '.env';
        $env   = is_file($file) ? (string) file_get_contents($file) : '';
        $env   = preg_replace('/^\s*cluster\.nodes\s*=.*$/m', 'cluster.nodes = "' . $value . '"', $env, 1, $count);

        if (file_put_contents($file, $count > 0 ? $env : rtrim((string) $env) . "\ncluster.nodes = \"{$value}\"\n", LOCK_EX) === false) {
            throw new ClusterException('Cannot write .env');
        }

        $this->config->nodes = $value;
        unset($nodes[$this->nodeName()]);
        $this->setPeers($nodes);
    }

    /** A fresh query on the log */
    public function log(): BaseBuilder
    {
        return $this->db->table('cluster_log');
    }

    /** How many nodes vote */
    public function size(): int
    {
        return count($this->voters()) + ($this->isNat() ? 0 : 1);
    }

    /** How many OTHER nodes make a majority together with this one */
    public function othersNeeded(): int
    {
        return intdiv($this->size(), 2);
    }

    /**
     * Last moment at which a majority is known to have heard this primary.
     */
    public function quorumAt(): int
    {
        $contacts = array_map(static fn (array $p): int => (int) $p['contact_at'], $this->voters());
        rsort($contacts);
        $needed = $this->othersNeeded();

        return max($this->state()['quorum_at'], $needed > 0 && isset($contacts[$needed - 1]) ? $contacts[$needed - 1] : 0);
    }

    // ----------------------------------------------------------------- writes

    /**
     * Runs $work in a transaction that holds the lock on the log position.
     */
    public function transaction(callable $work): mixed
    {
        $this->lock();
        $this->locked++;

        try {
            $result = $work();

            if ($this->db->transStatus() === false) {
                throw new ClusterException('Database error: ' . $this->db->error()['message']);
            }

            if (! $this->db->transCommit()) {
                throw new ClusterException('Commit failed: ' . $this->db->error()['message']);
            }
        } catch (Throwable $e) {
            $this->db->transRollback();

            if ($this->db->transDepth === 0) {
                $this->db->resetTransStatus();
            }

            throw $e;
        } finally {
            $this->locked--;
        }

        return $result;
    }

    /**
     * Opens the transaction and takes the row lock first, so that concurrent
     * writers queue up here. Some databases (SQLite) refuse at once instead of
     * waiting; nothing has happened yet at this point, so trying again is safe.
     */
    private function lock(): void
    {
        $nested   = $this->db->transDepth > 0;
        $deadline = microtime(true) + $this->config->lockWait;
        $table    = $this->db->prefixTable('cluster_state');
        $sql      = $this->lockingReads()
            ? "SELECT head FROM {$table} WHERE id = 1 FOR UPDATE"
            : "UPDATE {$table} SET head = head WHERE id = 1";

        while (true) {
            $this->db->transBegin();
            $error = null;

            try {
                if ($this->db->query($sql) !== false) {
                    return;
                }
            } catch (Throwable $e) {
                $error = $e;
            }

            $message = $error?->getMessage() ?? (string) $this->db->error()['message'];
            $this->db->transRollback();

            if (! $nested) {
                $this->db->resetTransStatus();
            }

            if ($nested || microtime(true) >= $deadline) {
                throw new ClusterException('Cannot lock the cluster state: ' . $message);
            }

            usleep(random_int(5_000, 40_000));
        }
    }

    /**
     * Writes that must not be lost: only the primary may do them, and with
     * syncWrites it returns only after a majority of nodes has the data.
     * Writes made outside write() are replicated too (see flush()), without
     * this answer.
     *
     * @throws NotPrimaryException this node is not the primary
     * @throws QuorumException     no majority ($saved tells if data was stored here)
     */
    public function write(callable $work): mixed
    {
        if ($this->depth > 0) {
            return $work();
        }

        $outer = $this->db->transDepth > 0;

        if (! $outer && ! $this->holdsLease()) {
            $this->noQuorum('No majority of nodes is reachable; nothing was saved.', false);
        }

        $count = 0;
        $this->depth++;

        try {
            $result = $this->transaction(function () use ($work, &$count) {
                $state = $this->state();

                if ($state['role'] !== 'primary') {
                    throw new NotPrimaryException($state['primary_name']);
                }

                $result = $work();
                $this->capture->note();

                do {
                    $count += $taken = $this->capture->harvest();
                } while ($taken >= Capture::BATCH);

                return $result;
            });
        } finally {
            $this->depth--;
        }

        // $work changed the structure: looked at now that its transaction is over
        if (! $outer && $this->capture->outdated()) {
            $this->flush();
        }

        if ($count === 0) {
            return $result;
        }

        if (! $outer) {
            $this->connector->wake();
        }

        // Inside a transaction of the caller, or without a majority to wait
        // for, the replicas get the change from the queue
        if (! $outer && $this->needsQuorum()) {
            $this->confirm();
        } else {
            $this->queue(Sync::NAME, once: true);
        }

        return $result;
    }

    /**
     * Puts the noted changes in the log and delivers them. Runs by itself at
     * the end of every request that wrote something, and in every cycle.
     *
     * @param float $seconds how long it may work
     * @param bool  $confirm with syncWrites: wait for a majority to have them
     *
     * @return bool there is more to do
     *
     * @throws QuorumException saved on this node, not confirmed by a majority
     */
    public function flush(float $seconds = 5.0, bool $confirm = true): bool
    {
        self::$dirty = false;
        $this->capture->note();

        // Inside a transaction of the caller the notes are not final yet
        if ($this->db->transDepth > 0 || ! $this->isPrimary() || ! $this->capture->pending()) {
            return false;
        }

        // A table changed since the last look: its definition goes into the log before its rows
        if ($this->config->structureCheck <= 0 || cache('cluster_structure') === null) {
            if ($this->config->structureCheck > 0) {
                cache()->save('cluster_structure', 1, $this->config->structureCheck);
            }

            $this->capture->refresh();
        }

        $until   = microtime(true) + $seconds;
        $count   = 0;
        $changes = 0;

        do {
            $count += $taken = $this->transaction(fn (): int => $this->isPrimary() ? $this->capture->harvest() : 0);

            // Changed since that look. Outside the transaction: triggers are made again
            if ($again = $this->capture->outdated() && $changes++ < 3) {
                $this->capture->refresh();
            }
        } while ($again || ($taken >= Capture::BATCH && microtime(true) < $until));

        if ($count > 0) {
            $this->connector->wake();
        }

        if ($count > 0 && $confirm && $this->needsQuorum()) {
            $this->confirm();
        } elseif ($count > 0) {
            $this->queue(Sync::NAME, once: true);
        }

        return $taken >= Capture::BATCH || $this->capture->outdated();
    }

    /**
     * May this primary still write? When the lease has run out it asks the
     * other nodes once more.
     */
    public function holdsLease(): bool
    {
        if (! $this->needsQuorum() || ! $this->isPrimary() || time() - $this->quorumAt() < $this->config->leaseSeconds) {
            return true;
        }

        $this->contactMajority($this->state()['head'], true);

        return ! $this->isPrimary() || time() - $this->quorumAt() < $this->config->leaseSeconds;
    }

    public function needsQuorum(): bool
    {
        return $this->config->autoFailover && $this->config->syncWrites && $this->size() > 2;
    }

    private function confirm(): void
    {
        if (! $this->contactMajority($this->state()['head'])) {
            $this->noQuorum('Saved on this node, but not confirmed by a majority. It may be lost on failover.', true);
        }
    }

    private function noQuorum(string $message, bool $saved): never
    {
        Events::trigger('cluster.quorumLost', $saved);

        throw new QuorumException($message, $saved);
    }

    /**
     * True once a majority has everything up to $target; it does not wait for
     * the nodes beyond the majority. Nodes that failed lately are asked only
     * if the others are not enough.
     *
     * @param bool $always also ask nodes known to be up to date (renews the lease)
     */
    private function contactMajority(int $target, bool $always = false): bool
    {
        $healthy = $failing = [];
        $count   = 0;

        foreach ($this->voters() as $peer) {
            if ($peer['last_error'] !== null) {
                $failing[] = $peer['name'];
            } elseif (! $always && (int) $peer['acked_seq'] >= $target) {
                $count++; // a concurrent request has delivered our entries
            } else {
                $healthy[] = $peer['name'];
            }
        }

        foreach ([$healthy, $failing] as $names) {
            $missing = $this->othersNeeded() - $count;

            if ($missing <= 0) {
                break;
            }

            foreach ($this->replication->pushAll($names, $target, $missing) as $result) {
                $count += is_int($result) && $result >= $target ? 1 : 0;
            }
        }

        return $count >= $this->othersNeeded();
    }

    /**
     * Heartbeat to every peer now. True if a majority is in touch.
     */
    public function beat(): bool
    {
        if (! $this->isPrimary()) {
            return false;
        }

        $this->replication->pushAll(array_column($this->peers(), 'name'));

        return $this->isPrimary() && time() - $this->quorumAt() < $this->config->leaseSeconds;
    }

    /**
     * Notes every existing row of the replicated tables (or of $tables) as
     * changed: data older than the cluster. flush() and the cycle turn the
     * notes into log entries, in portions.
     *
     * @param list<string>|null $tables
     */
    public function seed(?array $tables = null): void
    {
        foreach ($tables ?? $this->tables() as $table) {
            $this->transaction(function () use ($table): void {
                if (! $this->isPrimary()) {
                    throw new NotPrimaryException($this->state()['primary_name']);
                }

                $this->capture->markAll($table);
            });
        }
    }

    // --------------------------------------------------- queue and tasks

    /**
     * @param bool $once do nothing if the same job is already waiting
     */
    public function queue(string $job, array $data = [], int $delay = 0, bool $once = false): void
    {
        if ($once && $this->queued($job)) {
            return;
        }

        $queue = service('queue');

        if ($delay > 0) {
            $queue->setDelay($delay);
        }

        $queue->push($this->config->queue, $job, $data);
    }

    /**
     * Is this job waiting (or, with $running, also being worked on)? Known
     * only for the database handler of Queue.
     */
    public function queued(string $job, bool $running = false): bool
    {
        try {
            $jobs = $this->jobs()?->like('payload', '"job":"' . $job . '"');

            if (! $running) {
                $jobs?->where('status', Status::PENDING->value);
            }

            return $jobs !== null && $jobs->countAllResults() > 0;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * What every cycle starts with (the "cluster-cycle" task).
     */
    public function cycle(): void
    {
        if ($this->config->stopped) {
            return;
        }

        try {
            $this->requeueStuck();
        } catch (Throwable $e) {
            log_message('warning', 'cluster: cannot look for stuck jobs: {message}', ['message' => $e->getMessage()]);
        }

        // A new table, a new column: the triggers follow
        try {
            $this->capture->refresh();

            // Without triggers: what other programs wrote is found by comparing everything
            $sweep = $this->config->captureSweep;

            if ($sweep > 0 && $this->capture->schema()['mode'] === 'queries' && cache('cluster_sweep') === null) {
                cache()->save('cluster_sweep', time(), $sweep);
                $this->capture->note(true);
            }
        } catch (Throwable $e) {
            log_message('error', 'cluster: cannot follow the changes of the database: {message}', ['message' => $e->getMessage()]);
        }

        // One waiting is enough; one whose worker died must not hold back the heartbeat
        $this->queue(Sync::NAME, once: true);

        if ($this->files->enabled()) {
            $this->queue(SyncFiles::NAME, once: true);
        }

        if ($this->twoWay() !== [] || $this->sharedFolders() !== []) {
            $this->queue(SyncTwoWay::NAME, once: true);
        }
    }

    /**
     * Queue marks a job as reserved while a worker has it and never looks at
     * it again if that worker dies (time limit, restart). Jobs mark their run
     * with a file: reserved without a recent mark means the worker is gone.
     */
    public function requeueStuck(): int
    {
        $count = 0;
        $rows  = $this->jobs()?->where('status', Status::RESERVED->value)->where('available_at <=', time() - 60)->get()->getResultArray() ?? [];

        foreach ($rows as $row) {
            $name = (string) (json_decode((string) $row['payload'], true)['job'] ?? '');
            $mark = $this->directory() . "job-{$name}.running";

            if (is_file($mark) && time() - filemtime($mark) < $this->config->jobStuckAfter) {
                continue;
            }

            $this->jobs()->where('id', $row['id'])->where('status', Status::RESERVED->value)->update(['status' => Status::PENDING->value]);
            log_message('warning', 'cluster: job {job} was interrupted; queued again', ['job' => $name]);
            $count++;
        }

        return $count;
    }

    /** Makes sure a full copy is on its way for this replica */
    public function ensureResync(): void
    {
        if (! $this->queued(ResyncNode::NAME, true)) {
            $this->queue(ResyncNode::NAME, ['auto' => true]);
        }
    }

    private function jobs(): ?BaseBuilder
    {
        $config = config('Queue');

        if ($config->defaultHandler !== 'database') {
            return null;
        }

        return db_connect($config->database['dbGroup'] ?? null)->table('queue_jobs')->where('queue', $this->config->queue);
    }

    /** Working files of the cluster: copies in transit, saved logs, job marks */
    public function directory(): string
    {
        $directory = WRITEPATH . 'cluster/';

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new ClusterException('Cannot create ' . $directory);
        }

        return $directory;
    }

    /**
     * Call from Config\Tasks::init(). "tasks:run" (cron) or the tick URL drive it.
     */
    public static function schedule(Scheduler $schedule): void
    {
        $config = config('Cluster');

        if ($config->stopped) {
            return;
        }

        self::prepareQueue();

        $schedule->call(static fn () => service('cluster')->cycle())->cron($config->cycleCron)->named('cluster-cycle');
        $schedule->command("queue:work {$config->queue} -stop-when-empty -max-time {$config->jobBudget}")->cron($config->cycleCron)->named('cluster-worker');
        $schedule->command('cluster:queue verify')->daily($config->verifyAt)->named('cluster-verify');
    }

    /**
     * The worker of Queue asks for SKIP LOCKED, which MySQL has since 8.0.1 and
     * MariaDB since 10.6: without this no job would ever run on older servers.
     */
    private static function prepareQueue(): void
    {
        $queue = config('Queue');

        if (empty($queue->database['skipLocked'])) {
            return;
        }

        try {
            $db = db_connect($queue->database['dbGroup'] ?? null);

            if ($db->DBDriver !== 'MySQLi') {
                return;
            }

            $version = (string) ($db->query('SELECT VERSION() AS v')->getRowArray()['v'] ?? '');
        } catch (Throwable) {
            return; // no database now: the worker will say so itself
        }

        // Some MariaDB servers put "5.5.5-" before their version
        $number = preg_match('/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $version, $match) === 1 ? $match[1] : '0';

        if (version_compare($number, stripos($version, 'mariadb') !== false ? '10.6.0' : '8.0.1', '<')) {
            $queue->database['skipLocked'] = false;
        }
    }

    /**
     * Rate limited run of the scheduled tasks, for the web (no cron daemon).
     *
     * @param list<string> $only task names; empty = all that are due
     */
    public function tick(array $only = ['cluster-cycle', 'cluster-worker']): bool
    {
        if ($this->config->stopped) {
            return false;
        }

        $now = time();
        $this->db->table('cluster_state')->where('id', 1)->where('tick_at <=', $now - $this->config->tickInterval)->update(['tick_at' => $now]);

        if ($this->db->affectedRows() < 1) {
            return false;
        }

        \CodeIgniter\CLI\CLI::init();
        ob_start();

        try {
            config('Tasks')->init(service('scheduler'));
            (new TaskRunner())->only($only)->run();
        } finally {
            ob_end_clean();
        }

        return true;
    }

    /**
     * Behind a NAT: once the answer is out, the connections to the other nodes
     * are kept open until about the next tick. Nothing on any other node.
     */
    public function connect(): void
    {
        if (! $this->isNat()) {
            return;
        }

        register_shutdown_function(function (): void {
            foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $finish) {
                if (function_exists($finish)) {
                    $finish();
                    break;
                }
            }

            $this->connector->run();
        });
    }

    public function status(): array
    {
        $schema = $this->capture->schema();

        return ['node' => $this->nodeName()] + $this->state() + [
            // For one behind a NAT also the address it connects from
            'peers'   => array_map(fn (array $p): array => $p['url'] === ClusterConfig::NAT ? $p + ['ip' => $this->connector->mailbox()->address($p['name'])] : $p, $this->peers()),
            'files'   => $this->files->state(),
            'tables'  => count($schema['tables']),
            'capture' => $schema['mode'],
            'waiting' => $this->db->table('cluster_changes')->countAllResults(),
        ];
    }
}
