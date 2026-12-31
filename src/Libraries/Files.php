<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CI4Cluster\Exceptions\ClusterException;
use CodeIgniter\Events\Events;
use Throwable;

/**
 * Keeps the files of the application the same on all nodes: its code and what
 * it stores under writable (uploads, sessions).
 *
 * As for the database, the primary is the source. A replica asks the primary
 * what it has (paths, sizes and content hashes; the digest of all tells in one
 * request whether anything changed), takes the files that differ, several per
 * request and large ones in pieces, and removes those the primary does not
 * have. Work stops when the job's time is up and goes on at the next run.
 *
 * Nothing is lost at once: a file that is replaced or removed goes to
 * writable/cluster/trash first, and an unusually large number of removals is
 * held back until the administrator confirms it.
 *
 * A node's .env and the cluster's own folder never leave or enter a node.
 */
class Files
{
    /** Never synchronised, wherever they are: the identity of a node and its installation code */
    private const OWN = ['.env', 'cluster-setup-code.txt'];

    private const HASH = 'xxh128';

    /** Entries of the list per request */
    private const PAGE = 2000;

    /** Seconds a request of another node may spend hashing new files */
    private const INDEX_SECONDS = 5;

    /** path => [size, mtime, hash]: what was hashed before, so that unchanged files are not read again */
    private ?array $index = null;

    private bool $indexChanged = false;

    /** The cluster's own folder, relative to the application folder */
    private ?string $own = null;

    public function __construct(private readonly Cluster $cluster)
    {
    }

    public function enabled(): bool
    {
        return $this->cluster->config->nodes !== '' && (bool) $this->option('files');
    }

    /**
     * What is synchronised, as the primary sees it: the replicas use its answer.
     *
     * @return array{paths: list<string>, exclude: list<string>, since: int}
     */
    public function scope(): array
    {
        $list = static fn (mixed $value): array => array_values(array_filter(array_map(
            static fn ($v): string => trim(str_replace('\\', '/', (string) $v), '/ '),
            (array) $value,
        ), static fn (string $v): bool => $v !== ''));

        return ['paths' => $list($this->option('filePaths')), 'exclude' => $list($this->option('fileExclude')), 'since' => $this->since()];
    }

    /**
     * The oldest modification time that is synchronised; 0 = no limit. Counted
     * from midnight (UTC), so that the files in scope change once a day.
     */
    private function since(): int
    {
        $age = strtolower(trim((string) $this->option('fileNewerThan')));

        if ($age === '') {
            return 0;
        }

        // Never "all files" by mistake
        if (preg_match('/^([1-9]\d{0,2})([dmy])$/', $age, $m) !== 1) {
            throw new ClusterException('cluster.fileNewerThan must be like "1m", "3m", "6m" or "1y", not "' . $age . '"');
        }

        $unit = ['d' => 'day', 'm' => 'month', 'y' => 'year'][$m[2]];

        return (int) strtotime("-{$m[1]} {$unit}", intdiv(time(), 86400) * 86400);
    }

    /**
     * For the status pages.
     *
     * @return array{enabled: bool, status: string, at?: int, fetched?: int, deleted?: int, held?: int, pending?: int}
     */
    public function state(): array
    {
        $enabled = false;

        try {
            $enabled = $this->enabled();
        } catch (Throwable) {
        }

        return ['enabled' => $enabled] + ($enabled ? $this->read('state.json') + ['status' => 'waiting'] : ['status' => 'off']);
    }

    // ------------------------------------------------------- the primary

    /**
     * Primary side, in its own job: hashes new and changed files ahead of the
     * questions of the replicas. True = out of time, more to hash.
     */
    public function index(): bool
    {
        [$files, $complete] = $this->scan($this->scope(), microtime(true) + $this->cluster->config->jobBudget);
        $this->note(['status' => 'source', 'at' => time(), 'pending' => count(array_filter($files, static fn (array $f): bool => $f[3] === null))]);

        return ! $complete;
    }

    /**
     * Primary side: answers a replica.
     *
     *  - head: is there anything new? (digest, number of files, what is synchronised)
     *  - list: the files, in pages
     *  - read: content, as many files or pieces as fit in one answer
     */
    public function serve(array $request): array
    {
        if (! $this->enabled()) {
            return ['status' => 'off'];
        }

        if (! $this->cluster->isPrimary()) {
            return ['status' => 'not-primary'];
        }

        if (str_starts_with((string) ($request['op'] ?? ''), 'shared-')) {
            return $this->serveShared($request);
        }

        switch ($request['op'] ?? '') {
            case 'head':
                $scope = $this->scope();

                // A node that does not know about ages would remove the old files
                if ($scope['since'] > 0 && empty($request['ages'])) {
                    return ['status' => 'old-package'];
                }

                [$files, $complete] = $this->scan($scope, microtime(true) + self::INDEX_SECONDS);

                if (! $complete) {
                    return ['status' => 'indexing'];
                }

                $digest = $this->digest($files);

                if (($this->read('manifest.json')['digest'] ?? '') !== $digest) {
                    $this->write('manifest.json', ['digest' => $digest, 'files' => $files]);
                }

                // A node that leaves some folders alone compares only the rest
                $without = array_filter((array) ($request['without'] ?? []), is_string(...));
                $goal    = $without === [] ? $digest : $this->digest(array_filter($files, fn (string $path): bool => ! $this->excluded($path, $without), ARRAY_FILTER_USE_KEY));

                return ['status' => 'ok', 'digest' => $digest, 'goal' => $goal, 'count' => count($files), 'scope' => $scope];

            case 'list':
                $manifest = $this->read('manifest.json');

                if (($manifest['digest'] ?? '') !== ($request['digest'] ?? null)) {
                    return ['status' => 'changed'];
                }

                $after   = (string) ($request['after'] ?? '');
                $entries = [];

                foreach ($manifest['files'] as $path => $file) {
                    if ($after !== '' && strcmp((string) $path, $after) <= 0) {
                        continue;
                    }

                    if (count($entries) === self::PAGE) {
                        return ['status' => 'ok', 'entries' => $entries, 'more' => true];
                    }

                    $entries[] = [(string) $path, ...$file];
                }

                return ['status' => 'ok', 'entries' => $entries, 'more' => false];

            // Which of these are here: a replica asks before removing what the list
            // does not have, as a file may be missing from it only for its age
            case 'exists':
                $scope = $this->scope();

                return ['status' => 'ok', 'paths' => array_values(array_filter(
                    (array) ($request['paths'] ?? []),
                    fn ($path): bool => is_string($path) && $this->inScope($path, $scope) && is_file($this->root() . '/' . $path),
                ))];

            case 'read':
                $manifest = $this->read('manifest.json')['files'] ?? [];
                $room     = max(1024, $this->cluster->config->fileChunk);
                $parts    = [];

                foreach ((array) ($request['files'] ?? []) as [$path, $offset]) {
                    // Only what the list offered: nothing else can be asked for
                    if (! is_string($path) || ! isset($manifest[$path]) || ! is_file($this->root() . '/' . $path)) {
                        $parts[] = ['path' => $path, 'gone' => true];

                        continue;
                    }

                    $data    = (string) file_get_contents($this->root() . '/' . $path, false, null, max(0, (int) $offset), $room);
                    $parts[] = ['path' => $path, 'offset' => (int) $offset, 'data' => base64_encode($data)];
                    $room -= strlen($data);

                    if ($room <= 0) {
                        break;
                    }
                }

                return ['status' => 'ok', 'parts' => $parts];
        }

        return ['status' => 'unknown'];
    }

    // ------------------------------- folders a node behind a NAT writes too
    //
    // As for two-way tables: what each file is on the node and on the primary
    // is compared with what it was on both. A change on one side goes to the
    // other; changed on both, the node wins; removed on one side, removed on the
    // other; many removals at once wait for confirmation. A file only one side
    // has at the first round is copied to the other: nothing is removed then.
    // Whatever is replaced or removed goes to the trash first, on both sides.

    /** Primary side: what a node behind a NAT asks about the folders it writes */
    private function serveShared(array $request): array
    {
        $from = (string) ($request['from'] ?? '');

        if (! $this->cluster->isNat($from)) {
            return ['status' => 'refused'];
        }

        $scope = $this->scope();
        // Only what this node synchronises itself, and never anything outside writable
        $shared = fn ($path): bool => is_string($path) && str_starts_with($path, 'writable/') && $this->inScope($path, $scope);

        switch ($request['op']) {
            case 'shared-list':
                $after = (string) ($request['after'] ?? '');

                if ($after === '') {
                    $folders = array_values(array_filter((array) ($request['folders'] ?? []), $shared));

                    if (count($folders) !== count((array) ($request['folders'] ?? []))) {
                        return ['status' => 'not-synchronised-here'];
                    }

                    [$files, $complete] = $this->scan(['paths' => $folders] + $scope, microtime(true) + self::INDEX_SECONDS);

                    if (! $complete) {
                        return ['status' => 'indexing'];
                    }

                    $this->write("shared-{$from}.json", ['files' => $files]);
                } else {
                    $files = $this->read("shared-{$from}.json")['files'] ?? [];
                }

                $entries = [];

                foreach ($files as $path => $file) {
                    if ($after !== '' && strcmp((string) $path, $after) <= 0) {
                        continue;
                    }

                    if (count($entries) === self::PAGE) {
                        return ['status' => 'ok', 'entries' => $entries, 'more' => true, 'since' => $scope['since'], 'exclude' => $scope['exclude']];
                    }

                    $entries[] = [(string) $path, ...$file];
                }

                return ['status' => 'ok', 'entries' => $entries, 'more' => false, 'since' => $scope['since'], 'exclude' => $scope['exclude']];

            case 'shared-read':
                $room  = max(1024, $this->cluster->config->fileChunk);
                $parts = [];

                foreach ((array) ($request['files'] ?? []) as [$path, $offset]) {
                    if (! $shared($path) || ! is_file($this->root() . '/' . $path)) {
                        $parts[] = ['path' => $path, 'gone' => true];

                        continue;
                    }

                    $data    = (string) file_get_contents($this->root() . '/' . $path, false, null, max(0, (int) $offset), $room);
                    $parts[] = ['path' => $path, 'offset' => (int) $offset, 'data' => base64_encode($data)];
                    $room -= strlen($data);

                    if ($room <= 0) {
                        break;
                    }
                }

                return ['status' => 'ok', 'parts' => $parts];

            case 'shared-put':
                $results = [];
                $stamp   = date('Ymd-His');

                foreach ((array) ($request['parts'] ?? []) as $piece) {
                    $path = $piece['path'] ?? null;

                    if (! $shared($path) || preg_match('/^[a-f0-9]{32}$/', (string) ($piece['hash'] ?? '')) !== 1) {
                        $results[] = [$path, 'refused'];

                        continue;
                    }

                    $part = $this->part($path, $piece['hash']);

                    if ((int) $piece['offset'] === 0) {
                        @unlink($part);
                    }

                    clearstatcache(true, $part);

                    if ((int) $piece['offset'] !== (is_file($part) ? filesize($part) : 0)) {
                        $results[] = [$path, 'again'];

                        continue;
                    }

                    file_put_contents($part, (string) base64_decode((string) $piece['data'], true), FILE_APPEND);

                    if (empty($piece['last'])) {
                        continue;
                    }

                    clearstatcache(true, $part);
                    $entry     = [$path, filesize($part), (int) $piece['mtime'], (int) $piece['mode'] & 0666, $piece['hash']];
                    $results[] = [$path, $this->place($entry, $part, $scope, $stamp) ? 'ok' : 'again'];
                }

                $this->saveIndex();

                return ['status' => 'ok', 'results' => $results];

            case 'shared-remove':
                $removed = [];
                $stamp   = date('Ymd-His');

                foreach ((array) ($request['paths'] ?? []) as $path) {
                    if ($shared($path)) {
                        if (is_file($this->root() . '/' . $path)) {
                            $this->trash($path, $stamp);
                        }

                        $removed[] = $path;
                    }
                }

                $this->saveIndex();
                $this->emptyTrash();

                return ['status' => 'ok', 'paths' => $removed];
        }

        return ['status' => 'unknown'];
    }

    /**
     * The node's side, one round for the folders of twoWayFiles.
     *
     * @param bool $force also the removals held back for being too many
     * @param bool $wait  for a round already running, instead of leaving it to it
     *
     * @return array{more: bool, report: array<string, int|string>}
     */
    public function share(bool $force = false, bool $wait = false): array
    {
        $done    = ['sent' => 0, 'fetched' => 0, 'removed' => 0, 'deleted' => 0, 'would' => 0, 'held' => 0, 'conflicts' => 0];
        $state   = $this->cluster->state();
        $folders = $this->cluster->sharedFolders();

        if ($folders === [] || $state['role'] !== 'replica' || $state['primary_name'] === '') {
            return ['more' => false, 'report' => []];
        }

        $lock = fopen($this->folder() . 'shared.lock', 'c');

        if ($lock === false || ! flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            return ['more' => false, 'report' => []];
        }

        $more = false;

        try {
            $more = $this->round($this->cluster->peer($state['primary_name']), $folders, $force, microtime(true) + $this->cluster->config->jobBudget, $done);
        } catch (Throwable $e) {
            $done['error'] = $e->getMessage();
            log_message('error', 'cluster: two-way synchronisation of files: {message}', ['message' => $e->getMessage()]);
        } finally {
            fclose($lock);
        }

        if ($done['held'] > 0) {
            log_message('warning', 'cluster: {held} file removals are held back; confirm with "php spark cluster:twoway --force"', ['held' => $done['held']]);
        }

        return ['more' => $more, 'report' => $done];
    }

    /** @return bool true = out of time, call again */
    private function round(array $peer, array $folders, bool $force, float $until, array &$done): bool
    {
        $theirs = $exclude = [];
        $since  = 0;
        $after  = '';

        do {
            $page = $this->ask($peer, ['op' => 'shared-list', 'folders' => $folders, 'after' => $after]);

            if ($page['status'] === 'indexing') {
                return false; // the next cycle
            }

            if ($page['status'] !== 'ok') {
                throw new ClusterException('the primary answers: ' . $page['status']);
            }

            foreach ($page['entries'] as $entry) {
                $theirs[$entry[0]] = $entry;
                $after             = $entry[0];
            }

            $since   = (int) $page['since'];
            $exclude = array_values(array_filter((array) $page['exclude'], is_string(...)));
        } while ($page['more']);

        $scope             = ['paths' => $folders, 'exclude' => $exclude, 'since' => $since];
        [$mine, $complete] = $this->scan($scope, $until);

        if (! $complete) {
            return true; // still reading new files
        }

        $base  = $this->read('shared.json');
        $write = $this->cluster->config->twoWayWrite;
        $send  = $remove = $fetch = $delete = [];

        foreach (array_keys($base + $mine + $theirs) as $path) {
            $path = (string) $path;
            $was  = $base[$path] ?? null;
            $here = $mine[$path][3] ?? null;
            $there = $theirs[$path][4] ?? null;

            if ($here === $there) {
                if ($here === null) {
                    unset($base[$path]);
                } else {
                    $base[$path] = $here;
                }
            } elseif ($there === null) {
                if ($was !== null && $here === $was) {
                    $delete[] = $path; // removed there, untouched here
                } else {
                    $send[] = $path;
                }
            } elseif ($here === null) {
                if ($was === null) {
                    $fetch[] = $path;
                } else {
                    $remove[] = $path; // removed here
                }
            } elseif ($was !== null && $here === $was) {
                $fetch[] = $path;
            } else {
                $done['conflicts'] += $was !== null && $there !== $was ? 1 : 0;
                $send[] = $path;
            }
        }

        // Gone from one side only because of its age: nothing to remove
        if ($since > 0) {
            foreach ($remove as $key => $path) {
                if (is_file($this->root() . '/' . $path)) {
                    unset($remove[$key], $base[$path]);
                }
            }

            foreach (array_chunk($delete, self::PAGE, true) as $paths) {
                $reply = $this->ask($peer, ['op' => 'exists', 'paths' => array_values($paths)]);

                if ($reply['status'] !== 'ok') {
                    throw new ClusterException('the primary answers: ' . $reply['status']);
                }

                foreach (array_intersect($paths, (array) $reply['paths']) as $key => $path) {
                    unset($delete[$key], $base[$path]);
                }
            }
        }

        // An emptied or unmounted folder on one side must not empty the other
        $limit = max(20, (int) (0.3 * max(count($mine), count($theirs))));

        if (! $force && count($remove) + count($delete) > $limit) {
            $done['held'] = count($remove) + count($delete);
            $remove = $delete = [];
        }

        $keep = function () use (&$base): void {
            $this->write('shared.json', $base);
        };
        $keep();

        foreach (array_chunk(array_values($remove), 500) as $paths) {
            $reply = $this->ask($peer, ['op' => 'shared-remove', 'paths' => $paths]);

            if ($reply['status'] !== 'ok') {
                throw new ClusterException('the primary does not remove: ' . $reply['status']);
            }

            foreach ($reply['paths'] as $path) {
                unset($base[$path]);
                $done['removed']++;
            }

            $keep();
        }

        $stamp = date('Ymd-His');

        foreach ($delete as $path) {
            if (! $write) {
                $done['would']++;
            } elseif (is_file($this->root() . '/' . $path)) {
                $this->trash($path, $stamp);
                unset($base[$path]);
                $done['deleted']++;
            }
        }

        $keep();
        $late = $this->send($peer, array_values($send), $mine, $base, $until, $done, $keep);

        if (! $write) {
            $done['would'] += count($fetch);
        } else {
            $plan = ['fetch' => array_map(static fn (string $path): array => $theirs[$path], $fetch), 'stamp' => $stamp];
            $this->fetch($peer, $plan, $scope, $until, 'shared-read');
            $left = array_column($plan['fetch'], 0);

            // Only what is really here: a file that changed or went while it was
            // read must not look like one removed here at the next round
            foreach (array_diff($fetch, $left) as $path) {
                if (($this->index[$path][2] ?? null) === $theirs[$path][4] && is_file($this->root() . '/' . $path)) {
                    $base[$path] = $theirs[$path][4];
                    $done['fetched']++;
                }
            }

            $late = $late || $left !== [];
        }

        $keep();
        $this->saveIndex();
        $this->emptyTrash();

        return $late;
    }

    /**
     * Sends files, several per request and large ones in pieces.
     *
     * @return bool true = out of time, some are left
     */
    private function send(array $peer, array $paths, array $mine, array &$base, float $until, array &$done, callable $keep): bool
    {
        $room  = max(1024, $this->cluster->config->fileChunk);
        $parts = [];
        $left  = $room;
        $flush = function () use (&$parts, &$left, $room, $peer, $mine, &$base, &$done, $keep): void {
            if ($parts === []) {
                return;
            }

            $reply = $this->ask($peer, ['op' => 'shared-put', 'parts' => $parts]);

            if ($reply['status'] !== 'ok') {
                throw new ClusterException('the primary does not take the files: ' . $reply['status']);
            }

            foreach ($reply['results'] as [$path, $result]) {
                if ($result === 'ok') {
                    $base[$path] = $mine[$path][3];
                    $done['sent']++;
                } elseif ($result === 'refused') {
                    log_message('warning', 'cluster: the primary refuses the file {path}', ['path' => $path]);
                }
            }

            $keep();
            $parts = [];
            $left  = $room;
        };

        foreach ($paths as $path) {
            if (microtime(true) >= $until) {
                $flush();

                return true;
            }

            [$size, $mtime, $mode, $hash] = $mine[$path];
            $offset                       = 0;

            do {
                $data = (string) @file_get_contents($this->root() . '/' . $path, false, null, $offset, $left);
                $last = $offset + strlen($data) >= $size || $data === '';

                $parts[] = ['path' => $path, 'offset' => $offset, 'data' => base64_encode($data), 'hash' => $hash, 'mtime' => $mtime, 'mode' => $mode, 'last' => $last];
                $offset += strlen($data);
                $left -= strlen($data);

                if ($left <= 0 || count($parts) >= 100) {
                    $flush();
                }
            } while (! $last);
        }

        $flush();

        return false;
    }

    private function part(string $path, string $hash): string
    {
        $temp = $this->folder() . 'tmp/';

        if (! is_dir($temp)) {
            mkdir($temp, 0700, true);
        }

        return $temp . md5($path) . '-' . $hash . '.put';
    }

    // -------------------------------------------------------- a replica

    /**
     * Replica side: makes this node's files those of the primary.
     *
     * @param bool $force also do the removals held back for being too many
     *
     * @return bool true = out of time, call again
     */
    public function pull(bool $force = false): bool
    {
        $state = $this->cluster->state();

        if ($state['role'] !== 'replica' || $state['primary_name'] === '') {
            return false;
        }

        $peer  = $this->cluster->peer($state['primary_name']);
        $until = microtime(true) + $this->cluster->config->jobBudget;
        $without = $this->cluster->excludedFolders();
        $head    = $this->ask($peer, ['op' => 'head', 'without' => $without, 'ages' => true]);

        if ($head['status'] !== 'ok') {
            // off, indexing, not-primary: nothing to do for now
            $this->note(['status' => $head['status'], 'at' => time()]);

            return false;
        }

        $scope             = ['paths' => array_filter((array) $head['scope']['paths'], is_string(...)), 'exclude' => [...array_filter((array) $head['scope']['exclude'], is_string(...)), ...$without], 'since' => (int) ($head['scope']['since'] ?? 0)];
        [$mine, $complete] = $this->scan($scope, $until);
        $plan              = $this->read('plan.json');

        // Old on the primary, newer here: left as they are, not compared
        $kept = $scope['since'] > 0 ? array_flip($this->read('kept.json')) : [];

        if ($complete && $this->digest(array_diff_key($mine, $kept)) === $head['goal']) {
            $this->note(['status' => 'ok', 'at' => time(), 'digest' => $head['digest'], 'pending' => 0]);
            @unlink($this->folder() . 'plan.json');
            $this->emptyTrash();

            return false;
        }

        if (($plan['digest'] ?? '') !== $head['digest'] || ($plan['goal'] ?? '') !== $head['goal'] || ($force && ($plan['held'] ?? 0) > 0)) {
            $plan = $this->plan($peer, $head['digest'], $scope, $mine, $force);

            if ($plan === null) {
                return true; // the primary changed while listing: start over
            }

            $plan['goal'] = $head['goal'];
        }

        try {
            $this->fetch($peer, $plan, $scope, $until);
        } finally {
            $this->saveIndex();
            $this->write('plan.json', $plan);
        }

        if ($plan['fetch'] !== []) {
            $this->note(['status' => 'syncing', 'at' => time(), 'pending' => count($plan['fetch']), 'held' => $plan['held']]);

            return true;
        }

        $deleted = 0;

        foreach ($plan['delete'] as $path) {
            if ($this->inScope($path, $scope) && is_file($this->root() . '/' . $path)) {
                $this->trash($path, $plan['stamp']);
                $deleted++;
            }
        }

        $plan['delete'] = [];
        $this->write('plan.json', $plan);
        $this->saveIndex();
        $this->emptyTrash();
        $this->note([
            'status' => $plan['held'] > 0 ? 'held' : 'ok', 'at' => time(), 'digest' => $head['digest'],
            'fetched' => $plan['total'], 'deleted' => $deleted, 'held' => $plan['held'], 'pending' => 0,
        ]);

        if ($plan['total'] > 0 || $deleted > 0) {
            log_message('info', 'cluster: files synchronised: {fetched} taken, {deleted} removed', ['fetched' => $plan['total'], 'deleted' => $deleted]);
            Events::trigger('cluster.filesSynced', $plan['total'], $deleted);
        }

        if ($plan['held'] > 0) {
            log_message('warning', 'cluster: {held} file removals are held back; confirm them on the control page of this node', ['held' => $plan['held']]);
        }

        return false;
    }

    /**
     * What to take and what to remove, from the list of the primary.
     */
    private function plan(array $peer, string $digest, array $scope, array $mine, bool $force): ?array
    {
        $fetch = $theirs = [];
        $after = '';

        do {
            $page = $this->ask($peer, ['op' => 'list', 'digest' => $digest, 'after' => $after]);

            if ($page['status'] !== 'ok') {
                return null;
            }

            foreach ($page['entries'] as $entry) {
                [$path, , , $mode, $hash] = $entry;
                $after                    = $path;

                if (! is_string($path) || ! $this->inScope($path, $scope)) {
                    continue;
                }

                $theirs[$path] = true;
                $local         = $mine[$path] ?? null;

                if ($local === null || $local[3] !== $hash) {
                    $fetch[] = $entry;
                } elseif ($local[2] !== $mode) {
                    @chmod($this->root() . '/' . $path, (int) $mode);
                }
            }
        } while ($page['more']);

        $delete = array_keys(array_diff_key($mine, $theirs));
        $held   = 0;
        $kept   = [];

        if ($scope['since'] > 0) {
            foreach (array_chunk($delete, self::PAGE) as $paths) {
                $reply = $this->ask($peer, ['op' => 'exists', 'paths' => $paths]);

                if ($reply['status'] !== 'ok') {
                    return null;
                }

                array_push($kept, ...array_values(array_intersect($paths, (array) $reply['paths'])));
            }

            $delete = array_values(array_diff($delete, $kept));
        }

        $this->write('kept.json', $kept);

        // A primary with an empty or unmounted folder must not empty the others
        if (! $force && count($delete) > max(20, (int) (0.3 * count($mine)))) {
            $held   = count($delete);
            $delete = [];
        }

        return ['digest' => $digest, 'fetch' => $fetch, 'delete' => $delete, 'held' => $held, 'total' => count($fetch), 'stamp' => date('Ymd-His')];
    }

    /**
     * Takes files of the plan until none is left or the time is up.
     */
    private function fetch(array $peer, array &$plan, array $scope, float $until, string $op = 'read'): void
    {
        $temp = $this->folder() . 'tmp/';

        if (! is_dir($temp)) {
            mkdir($temp, 0700, true);
        }

        while ($plan['fetch'] !== [] && microtime(true) < $until) {
            $wanted = [];

            foreach (array_slice($plan['fetch'], 0, 50, true) as $key => $entry) {
                $part           = $temp . md5($entry[0]) . '-' . $entry[4] . '.part';
                $wanted[$entry[0]] = [$key, $part, is_file($part) ? filesize($part) : 0];
            }

            $reply = $this->ask($peer, ['op' => $op, 'files' => array_map(static fn (string $path, array $w): array => [$path, $w[2]], array_keys($wanted), $wanted)]);

            if ($reply['status'] !== 'ok' || $reply['parts'] === []) {
                throw new ClusterException('The primary does not give the files: ' . $reply['status']);
            }

            foreach ($reply['parts'] as $piece) {
                [$key, $part, $have] = $wanted[$piece['path']] ?? [null, null, null];

                if ($key === null) {
                    continue;
                }

                if (! empty($piece['gone'])) {
                    unset($plan['fetch'][$key]); // changed on the primary meanwhile: the next list has it

                    continue;
                }

                if ((int) $piece['offset'] !== $have) {
                    continue;
                }

                $data = (string) base64_decode($piece['data'], true);
                file_put_contents($part, $data, FILE_APPEND);
                clearstatcache(true, $part);

                // An empty piece means the end, whatever the list said about the size
                if (filesize($part) >= (int) $plan['fetch'][$key][1] || $data === '') {
                    $this->place($plan['fetch'][$key], $part, $scope, $plan['stamp']);
                    unset($plan['fetch'][$key]);
                }
            }
        }
    }

    /**
     * Puts a downloaded file in its place, if it is what the list promised.
     */
    private function place(array $entry, string $part, array $scope, string $stamp): bool
    {
        [$path, $size, $mtime, $mode, $hash] = $entry;

        if (! $this->inScope($path, $scope) || hash_file(self::HASH, $part) !== $hash) {
            @unlink($part); // written to at the source while copying: the next round takes it

            return false;
        }

        $target = $this->root() . '/' . $path;

        if (is_file($target)) {
            $this->trash($path, $stamp);
        }

        if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0755, true) && ! is_dir(dirname($target))) {
            throw new ClusterException('Cannot create the folder of ' . $path);
        }

        if (! @rename($part, $target) && ! (@copy($part, $target) && @unlink($part))) {
            throw new ClusterException('Cannot write ' . $path);
        }

        @chmod($target, (int) $mode);
        @touch($target, (int) $mtime);
        clearstatcache(true, $target);
        $this->loadIndex();
        $this->index[$path] = [(int) $size, (int) filemtime($target), $hash];
        $this->indexChanged = true;

        return true;
    }

    // ---------------------------------------------------- the file system

    /**
     * The files in scope (not older than "since"): path => [size, mtime, mode, hash]. The hash is null
     * for files there was no time to read (then "complete" is false).
     *
     * @return array{0: array<string, array{0: int, 1: int, 2: int, 3: string|null}>, 1: bool}
     */
    public function scan(array $scope, float $until): array
    {
        $this->loadIndex();
        $files    = $seen = [];
        $complete = true;
        $walk     = function (string $path) use (&$walk, &$files, &$seen, &$complete, $scope, $until): void {
            $full = $this->root() . '/' . $path;

            if ($this->excluded($path, $scope['exclude'])) {
                return;
            }

            if (is_dir($full)) {
                // Links are followed, each real folder once
                $real = (string) realpath($full);

                if (isset($seen[$real])) {
                    return;
                }

                $seen[$real] = true;

                foreach (scandir($full) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $walk($path . '/' . $entry);
                    }
                }

                return;
            }

            $stat = @stat($full);

            if ($stat === false || ! is_file($full) || $stat['mtime'] < ($scope['since'] ?? 0)) {
                return;
            }

            $known = $this->index[$path] ?? null;
            $hash  = null;

            if ($known !== null && $known[0] === $stat['size'] && $known[1] === $stat['mtime']) {
                $hash = $known[2];
            } elseif (microtime(true) < $until && ($hash = @hash_file(self::HASH, $full) ?: null) !== null) {
                $this->index[$path] = [$stat['size'], $stat['mtime'], $hash];
                $this->indexChanged = true;
            }

            $complete     = $complete && $hash !== null;
            $files[$path] = [$stat['size'], $stat['mtime'], $stat['mode'] & 0777, $hash];
        };

        foreach ($scope['paths'] as $path) {
            if ($this->valid($path)) {
                $walk($path);
            }
        }

        ksort($files, SORT_STRING);

        // Forget what is gone
        if ($complete) {
            $known       = count($this->index);
            $this->index = array_filter($this->index, static function (string $path) use ($files, $scope): bool {
                if (isset($files[$path])) {
                    return true;
                }

                foreach ($scope['paths'] as $root) {
                    if ($path === $root || str_starts_with($path, $root . '/')) {
                        return false;
                    }
                }

                return true;
            }, ARRAY_FILTER_USE_KEY);
            $this->indexChanged = $this->indexChanged || count($this->index) !== $known;
        }

        $this->saveIndex();

        return [$files, $complete];
    }

    /** One value for all the files: equal on two nodes when their files are */
    public function digest(array $files): string
    {
        $hash = hash_init('sha256');

        foreach ($files as $path => [$size, , $mode, $content]) {
            hash_update($hash, "{$path}\0{$size}\0{$mode}\0{$content}\n");
        }

        return hash_final($hash);
    }

    private function valid(string $path): bool
    {
        return $path !== '' && $path[0] !== '/' && ! str_contains($path, '\\') && ! str_contains($path, "\0")
            && preg_match('#(^|/)\.\.?(/|$)#', $path) !== 1;
    }

    /** A well-formed path inside what is synchronised */
    private function inScope(string $path, array $scope): bool
    {
        if (! $this->valid($path) || $this->excluded($path, $scope['exclude'])) {
            return false;
        }

        foreach ($scope['paths'] as $root) {
            if ($path === $root || str_starts_with($path, $root . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A pattern without "/" is tried on every name of the path (".git", "*.tmp");
     * one with "/" is a path from the application folder ("writable/logs").
     */
    private function excluded(string $path, array $exclude): bool
    {
        $names = explode('/', $path);
        $own   = $this->own ??= trim(substr(str_replace('\\', '/', $this->cluster->directory()), strlen($this->root())), '/');

        if ($path === $own || str_starts_with($path, $own . '/') || array_intersect(self::OWN, $names) !== []) {
            return true;
        }

        // "!code": nothing outside writable (a node with two-way tables keeps its own)
        if (in_array('!code', $exclude, true) && $names[0] !== 'writable') {
            return true;
        }

        // "+folder": of writable, only these are wanted (natIncludeWritable)
        $only = array_filter($exclude, static fn (string $pattern): bool => str_starts_with($pattern, '+'));

        if ($only !== [] && $names[0] === 'writable' && ! $this->wanted($names, $only)) {
            return true;
        }

        foreach (array_diff($exclude, $only) as $pattern) {
            if (str_contains($pattern, '/')) {
                if ($path === $pattern || str_starts_with($path, $pattern . '/') || fnmatch($pattern, $path)) {
                    return true;
                }
            } else {
                foreach ($names as $name) {
                    if (fnmatch($pattern, $name)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** Is the path inside one of the "+folders", or a folder on the way to one? */
    private function wanted(array $names, array $only): bool
    {
        foreach ($only as $pattern) {
            $parts = explode('/', substr($pattern, 1));

            for ($i = min(count($names), count($parts)) - 1; $i >= 0 && fnmatch($parts[$i], $names[$i]); $i--) {
            }

            if ($i < 0) {
                return true;
            }
        }

        return false;
    }

    /** Out of the way, not gone: kept fileTrashDays in writable/cluster/trash */
    private function trash(string $path, string $stamp): void
    {
        $file = $this->root() . '/' . $path;

        if ($this->cluster->config->fileTrashDays <= 0) {
            @unlink($file);
        } else {
            $kept = $this->cluster->directory() . 'trash/' . $stamp . '/' . $path;

            if (! is_dir(dirname($kept))) {
                mkdir(dirname($kept), 0700, true);
            }

            if (! @rename($file, $kept) && ! (@copy($file, $kept) && @unlink($file))) {
                throw new ClusterException('Cannot move ' . $path . ' out of the way');
            }
        }

        $this->loadIndex();
        unset($this->index[$path]);
        $this->indexChanged = true;

        // Folders left empty go too, up to the application folder
        for ($dir = dirname($file); strlen($dir) > strlen($this->root()) && @rmdir($dir); $dir = dirname($dir)) {
        }
    }

    private function emptyTrash(): void
    {
        $limit = time() - max(0, $this->cluster->config->fileTrashDays) * 86400;

        foreach (glob($this->cluster->directory() . 'trash/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < $limit) {
                $this->remove($dir);
            }
        }
    }

    private function remove(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                is_dir($dir . '/' . $entry) && ! is_link($dir . '/' . $entry) ? $this->remove($dir . '/' . $entry) : @unlink($dir . '/' . $entry);
            }
        }

        @rmdir($dir);
    }

    // ------------------------------------------------------------ helpers

    private function ask(array $peer, array $request): array
    {
        return $this->cluster->replication->send($peer, 'cluster/files', $request) + ['status' => 'unknown'];
    }

    /** Options can be changed at runtime, cluster wide, with setting() */
    private function option(string $name): mixed
    {
        try {
            return setting('Cluster.' . $name);
        } catch (Throwable) {
            return $this->cluster->config->{$name};
        }
    }

    /** The application folder: paths are relative to it */
    private function root(): string
    {
        return rtrim(str_replace('\\', '/', ROOTPATH), '/');
    }

    private function folder(): string
    {
        $folder = $this->cluster->directory() . 'files/';

        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }

        return $folder;
    }

    private function read(string $name): array
    {
        $data = is_file($this->folder() . $name) ? json_decode((string) file_get_contents($this->folder() . $name), true) : null;

        return is_array($data) ? $data : [];
    }

    private function write(string $name, array $data): void
    {
        file_put_contents($this->folder() . $name, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }

    private function note(array $state): void
    {
        $this->write('state.json', $state);
    }

    private function loadIndex(): void
    {
        $this->index ??= $this->read('index.json');
    }

    private function saveIndex(): void
    {
        if ($this->indexChanged) {
            $this->write('index.json', $this->index ?? []);
            $this->indexChanged = false;
        }
    }
}
