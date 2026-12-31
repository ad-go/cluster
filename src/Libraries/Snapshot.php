<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CI4Cluster\Exceptions\ClusterException;
use Throwable;

/**
 * Full copy of the replicated tables, for a replica the log cannot bring up to
 * date (too old or diverged). The primary writes a file at one log position,
 * a part of it in every request the replica makes. The replica downloads it in
 * pieces, then replaces its tables in portions; all of them go on where they
 * stopped if the request ends or a node restarts.
 * While the tables are being replaced the node is "loading": it serves no
 * data of its own and is no candidate.
 */
class Snapshot
{
    /** Seconds after which a copy nobody asks for any more is deleted */
    private const EXPIRES = 3600;

    public function __construct(private readonly Cluster $cluster)
    {
    }

    /**
     * Primary side: one piece of a copy, or "building" while it is being written.
     *
     * @return array{status: string, id: string, size?: int, offset?: int, data?: string}
     */
    public function chunk(array $request): array
    {
        $id = (string) ($request['id'] ?? '');

        // The replica waits for the answer: work for half that time
        $until = microtime(true) + max(1.0, $this->cluster->config->timeout / 2);

        if (preg_match('/^\d+-[a-f0-9]{16}$/', $id) !== 1 || (! is_file($this->path($id)) && ! $this->continues($id))) {
            $without = array_values(array_filter((array) ($request['without'] ?? []), is_string(...)));
            $id      = $this->unfinished($without) ?? $this->start($without);
        }

        if (! is_file($this->path($id)) && ! $this->build($id, $until)) {
            return ['status' => 'building', 'id' => $id];
        }

        touch($this->path($id)); // in use
        clearstatcache();

        $size   = filesize($this->path($id));
        $offset = max(0, min($size, (int) ($request['offset'] ?? 0)));
        $data   = file_get_contents($this->path($id), false, null, $offset, $this->cluster->config->snapshotChunk);

        return ['status' => 'ok', 'id' => $id, 'size' => $size, 'offset' => $offset, 'data' => base64_encode((string) $data)];
    }

    /**
     * Replica side: throw away the local copy and take the primary's. The local
     * log is saved first, it may hold writes nobody else has.
     *
     * @return bool true = out of time (Config\Cluster::$jobBudget), call again
     */
    public function resync(): bool
    {
        $state = $this->cluster->state();

        if ($state['role'] !== 'replica' || $state['primary_name'] === '') {
            throw new ClusterException('Only a replica with a known primary can be resynchronised.');
        }

        $primary = $state['primary_name'];
        $peer    = $this->cluster->peer($primary);
        $lock    = fopen($this->cluster->directory() . 'download.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return false; // already being done
        }

        $until = microtime(true) + $this->cluster->config->jobBudget;

        try {
            [$id, $source] = $this->meta();

            // What we have is of another primary: its history may not be this one's
            if ($id !== '' && $source !== $primary) {
                $this->forget();
                $id = '';
            }

            $part = $this->cluster->directory() . 'incoming.part';
            $full = $this->cluster->directory() . 'incoming.jsonl';

            if (! is_file($full)) {
                do {
                    clearstatcache();
                    $have  = $id !== '' && is_file($part) ? filesize($part) : 0;
                    $reply = $this->cluster->replication->send($peer, 'cluster/snapshot', ['id' => $id, 'offset' => $have, 'without' => $this->cluster->tableRule()]);
                    $ready = ($reply['status'] ?? '') === 'ok';

                    if (! $ready && ($reply['status'] ?? '') !== 'building') {
                        throw new ClusterException("No copy from {$primary}: " . ($reply['status'] ?? 'unknown'));
                    }

                    if ($reply['id'] !== $id) {
                        // a new copy: start again
                        $this->forget();
                        $id = $reply['id'];
                        file_put_contents($this->cluster->directory() . 'incoming.id', $id . "\n" . $primary);
                        file_put_contents($part, '');
                        $have = 0;
                    }

                    if (! $ready) {
                        if (microtime(true) >= $until) {
                            return true;
                        }

                        usleep(200_000);

                        continue;
                    }

                    if ((int) $reply['offset'] === $have) {
                        $data = base64_decode($reply['data'], true);
                        file_put_contents($part, $data, FILE_APPEND);
                        $have += strlen($data);

                        if ($data === '' && $have < (int) $reply['size']) {
                            throw new ClusterException('The copy is incomplete.');
                        }
                    }

                    if ($have < (int) $reply['size'] && microtime(true) >= $until) {
                        return true;
                    }
                } while (! $ready || $have < (int) $reply['size']);

                rename($part, $full);
            }

            $state = $this->cluster->state();

            // load_pos 0: nothing of this file has been loaded
            if ($state['sync'] !== 'loading' || $state['load_pos'] === 0) {
                $this->begin($full, $primary);
            }

            while (! $this->load($full, $primary)) {
                if (microtime(true) >= $until) {
                    return true;
                }
            }

            $this->forget();
        } finally {
            fclose($lock);
        }

        // Tells the primary where we are now; it would find out by itself too
        try {
            $this->cluster->replication->send($peer, 'cluster/beat', ['rewind' => true]);
        } catch (Throwable) {
        }

        return false;
    }

    /** @return array{0: string, 1: string} id and source of the copy being received */
    private function meta(): array
    {
        $file = $this->cluster->directory() . 'incoming.id';

        return is_file($file) ? explode("\n", (string) file_get_contents($file)) + ['', ''] : ['', ''];
    }

    /** Gives up the copy being received, if there is one: it was asked for without a table needed now */
    public function discard(): void
    {
        $lock = fopen($this->cluster->directory() . 'download.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new ClusterException('Cannot stop the copy in progress.');
        }

        $this->forget();
        fclose($lock);
    }

    /** Drops what was received; a load in progress starts over with the next copy */
    private function forget(): void
    {
        foreach (['incoming.id', 'incoming.part', 'incoming.jsonl'] as $file) {
            @unlink($this->cluster->directory() . $file);
        }

        $this->cluster->setState(['load_pos' => 0]);
    }

    /**
     * The oldest log position of the copies in use, null if there is none. The
     * log is kept from there on: a replica goes on with it after the copy.
     */
    public function position(): ?int
    {
        $positions = [];

        foreach (glob($this->cluster->directory() . 'snapshot-*') ?: [] as $file) {
            if ((int) @filemtime($file) < time() - self::EXPIRES) {
                @unlink($file);
            } elseif (preg_match('/snapshot-(\d+)-/', basename($file), $m) === 1) {
                $positions[] = (int) $m[1];
            }
        }

        return $positions === [] ? null : min($positions);
    }

    /**
     * A copy begun and not finished: one for all the replicas that ask for the
     * same tables, also for one that did not get the answer with its number.
     *
     * @param list<string> $without
     */
    private function unfinished(array $without): ?string
    {
        foreach (glob($this->cluster->directory() . 'snapshot-*.progress') ?: [] as $file) {
            $id = substr(basename($file, '.progress'), strlen('snapshot-'));

            if (is_file($this->path($id) . '.part') && $this->continues($id)) {
                if ($this->header($id)['without'] === $without) {
                    return $id;
                }

                continue;
            }

            @unlink($this->path($id) . '.part');
            @unlink($file);
        }

        return null;
    }

    /** Can the copy begun in an earlier request be continued? */
    private function continues(string $id): bool
    {
        $header = $this->header($id);
        $state  = $this->cluster->state();

        // Rows of a table altered meanwhile would not fit its definition in the copy
        return $header !== null && is_file($this->progress($id)) && $state['role'] === 'primary' && $state['epoch'] === (int) $header['epoch']
            && $this->cluster->capture->definitions() === $header['schema'];
    }

    private function header(string $id): ?array
    {
        $file = @fopen($this->path($id) . '.part', 'r');

        if ($file === false) {
            return null;
        }

        $header = json_decode((string) fgets($file), true);
        fclose($file);

        return is_array($header) ? $header : null;
    }

    /**
     * Starts a copy: its position in the log, the tables and their definitions.
     *
     * @param list<string> $without tables whose rows are left out
     */
    private function start(array $without): string
    {
        $this->position(); // deletes the old ones

        // Changes not yet in the log are logged first, so the copy starts as close to the log as it can
        $this->cluster->flush(max(1.0, $this->cluster->config->timeout / 4), false);

        // Only the position is read under the lock. The tables are read after it,
        // without holding back writes: a row changed meanwhile is in the copy as
        // it was read and comes again from the log, which gives the same row.
        [$state, $tables, $schema] = $this->cluster->transaction(function () use ($without): array {
            $state = $this->cluster->state();

            if ($state['role'] !== 'primary') {
                throw new ClusterException('not-primary');
            }

            $state['entry'] = $state['head'] > 0 ? $this->cluster->replication->entry($state['head']) : null;

            return [$state, array_values(array_filter($this->cluster->tables(), static fn (string $table): bool => ! Cluster::skips($without, $table))), $this->cluster->capture->definitions()];
        });

        $id     = $state['head'] . '-' . bin2hex(random_bytes(8));
        $header = json_encode(['seq' => $state['head'], 'epoch' => $state['epoch'], 'entry' => $state['entry'], 'tables' => $tables, 'without' => $without, 'schema' => $schema], JSON_THROW_ON_ERROR) . "\n";

        if (file_put_contents($this->path($id) . '.part', $header) !== strlen($header)) {
            throw new ClusterException('Cannot write the copy.');
        }

        $this->remember($id, ['tables' => $tables, 'after' => null, 'size' => strlen($header)]);

        return $id;
    }

    /**
     * Writes the next rows of the copy, until $until. Tables are read in the
     * order of their primary key and go on after the last key written; those
     * that cannot be are read at once.
     *
     * @return bool true = the copy is complete
     */
    private function build(string $id, float $until): bool
    {
        $file = fopen($this->path($id) . '.part', 'r+');

        if ($file === false || ! flock($file, LOCK_EX | LOCK_NB)) {
            return false; // an earlier request is still writing it
        }

        try {
            clearstatcache();

            if (is_file($this->path($id))) {
                return true;
            }

            $progress = json_decode((string) file_get_contents($this->progress($id)), true, 512, JSON_THROW_ON_ERROR);

            // Written after the last note of the progress: written again
            ftruncate($file, $progress['size']);
            fseek($file, $progress['size']);

            while ($progress['tables'] !== []) {
                if (microtime(true) >= $until) {
                    return false;
                }

                $after = $this->copyRows($file, $progress['tables'][0], $progress['after']);

                if ($after === null) {
                    array_shift($progress['tables']);
                }

                $progress['after'] = $after;
                $progress['size']  = ftell($file);

                if (! fflush($file)) {
                    throw new ClusterException('Cannot write the copy.');
                }

                $this->remember($id, $progress);
            }

            rename($this->path($id) . '.part', $this->path($id));
            @unlink($this->progress($id));

            return true;
        } finally {
            fclose($file);
        }
    }

    /**
     * @param resource                  $file
     * @param array<string, mixed>|null $after the last key written, null at the start of the table
     *
     * @return array<string, mixed>|null the key to go on after, null when the table is complete
     */
    private function copyRows($file, string $table, ?array $after): ?array
    {
        $replication = $this->cluster->replication;
        $info        = $this->cluster->capture->schema()['tables'][$table];
        $builder     = $this->cluster->connection()->table($table);
        $limit       = max(1, $this->cluster->config->loadRows);

        if ($info['ordered']) {
            foreach ($info['keys'] as $key) {
                $builder->orderBy($key);
            }

            $builder->limit($limit);

            if ($after !== null) {
                $last = $replication->decodeRow($after);
                // (a > 1) or (a = 1 and b > 2) ...; the first condition lets the index be used
                $builder->where($info['keys'][0] . ' >=', $last[$info['keys'][0]])->groupStart();

                foreach ($info['keys'] as $i => $key) {
                    $builder->orGroupStart();

                    foreach (array_slice($info['keys'], 0, $i) as $before) {
                        $builder->where($before, $last[$before]);
                    }

                    $builder->where($key . ' >', $last[$key])->groupEnd();
                }

                $builder->groupEnd();
            }
        }

        $query = $builder->get();
        $count = 0;
        $row   = null;

        while ($next = $query->getUnbufferedRow('array')) {
            $row  = $next;
            $line = json_encode(['t' => $table, 'r' => $replication->encodeRow($row)], JSON_THROW_ON_ERROR) . "\n";

            if (fwrite($file, $line) !== strlen($line)) {
                throw new ClusterException('Cannot write the copy.');
            }

            $count++;
        }

        $query->freeResult();

        return $info['ordered'] && $count === $limit ? $replication->encodeRow(array_intersect_key($row, array_flip($info['keys']))) : null;
    }

    private function remember(string $id, array $progress): void
    {
        $file = $this->progress($id);

        // Complete or not at all
        if (file_put_contents($file . '.new', json_encode($progress, JSON_THROW_ON_ERROR)) === false || ! rename($file . '.new', $file)) {
            throw new ClusterException('Cannot write the copy.');
        }
    }

    /**
     * First step of loading: the old data goes, the node becomes "loading".
     */
    private function begin(string $path, string $primary): void
    {
        $file   = fopen($path, 'r');
        $header = json_decode((string) fgets($file), true, 512, JSON_THROW_ON_ERROR);
        $start  = ftell($file);
        fclose($file);

        // The tables become those of the primary, before any row is loaded
        $lock = $this->cluster->structureLock(true);

        try {
            if (! $this->cluster->capture->adopt($header['schema'], true)) {
                throw new ClusterException('Cannot make the tables match the primary.');
            }
        } finally {
            fclose($lock);
        }

        $current = $this->cluster->transaction(function () use ($header, $primary, $start): bool {
            $state = $this->cluster->state();

            if ($state['role'] !== 'replica' || $state['primary_name'] !== $primary || (int) $header['epoch'] < $state['epoch']) {
                return false;
            }

            if ($state['sync'] !== 'loading') {
                $this->keepLog(); // when loading it is saved already, and gone
            }

            $db     = $this->cluster->connection();
            $tables = array_diff($header['tables'], $this->cluster->capture->local());

            // All of them are emptied, so nothing has to cascade: a table this node
            // does not follow keeps its rows, whatever they refer to
            $db->disableForeignKeyChecks();

            try {
                $this->cluster->capture->applying(static function () use ($db, $tables): void {
                    foreach (array_reverse($tables) as $table) {
                        $db->table($table)->where('1 = 1')->delete();
                    }
                });
            } finally {
                $db->enableForeignKeyChecks();
            }

            $this->cluster->log()->where('seq >', 0)->delete();
            $this->cluster->capture->forget();
            $this->cluster->setState(['sync' => 'loading', 'head' => 0, 'load_pos' => $start]);

            return true;
        });

        if (! $current) {
            // Made under an older epoch: take a new one
            $this->forget();

            throw new ClusterException('The primary changed while copying.');
        }
    }

    /**
     * Loads the next rows (loadRows per transaction). True when all are in.
     */
    private function load(string $path, string $primary): bool
    {
        return $this->cluster->transaction(function () use ($path, $primary): bool {
            $state = $this->cluster->state();

            if ($state['role'] !== 'replica' || $state['primary_name'] !== $primary || $state['sync'] !== 'loading' || $state['load_pos'] === 0) {
                throw new ClusterException('The primary changed while copying.');
            }

            $db     = $this->cluster->connection();
            $file   = fopen($path, 'r');

            // Rows of a child may have been read after those of its parent changed
            $db->disableForeignKeyChecks();
            $header = json_decode((string) fgets($file), true, 512, JSON_THROW_ON_ERROR);
            fseek($file, $state['load_pos']);

            // Lines come table by table: insert them in groups
            $table = '';
            $rows  = [];
            $count = 0;
            $limit = max(1, $this->cluster->config->loadRows);
            $local = $this->cluster->capture->local();
            $write = static function () use ($db, &$table, &$rows): void {
                if ($rows === []) {
                    return;
                }

                // Read at different moments, two rows may have the same unique value:
                // the later one stays, the log brings the other one as it is now
                foreach ($db->table($table)->testMode()->insertBatch($rows) as $sql) {
                    $db->query(preg_replace('/^\s*INSERT\b/', 'REPLACE', $sql));
                }

                $rows = [];
            };

            while ($count < $limit && ($line = fgets($file)) !== false) {
                $data = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

                if ($data['t'] !== $table || count($rows) >= 200) {
                    $this->cluster->capture->applying($write);
                    $table = $data['t'];
                }

                if (! in_array($table, $local, true)) {
                    $rows[] = $this->cluster->capture->writable($table, $this->cluster->replication->decodeRow($data['r']));
                }

                $count++;
            }

            $this->cluster->capture->applying($write);
            $db->enableForeignKeyChecks();
            $position = ftell($file);
            $done     = $count < $limit;
            fclose($file);

            if (! $done) {
                $this->cluster->setState(['load_pos' => $position]);

                return false;
            }

            if ($header['entry'] !== null) {
                $this->cluster->replication->store([$header['entry']]);
            }

            $this->cluster->setState(['head' => (int) $header['seq'], 'sync' => 'ok', 'load_pos' => 0, 'leader_seen' => time()]);

            return true;
        });
    }

    /** Saves the log about to be discarded; the last five are kept */
    private function keepLog(): void
    {
        $query = $this->cluster->log()->orderBy('seq')->get();
        $file  = null;

        while ($row = $query->getUnbufferedRow('array')) {
            $file ??= fopen($this->cluster->directory() . 'discarded-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.jsonl', 'w');
            fwrite($file, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
        }

        if ($file !== null) {
            fclose($file);
        }

        $saved = glob($this->cluster->directory() . 'discarded-*') ?: [];

        foreach (array_slice($saved, 0, max(0, count($saved) - 5)) as $old) {
            unlink($old);
        }
    }

    private function path(string $id): string
    {
        return $this->cluster->directory() . "snapshot-{$id}.jsonl";
    }

    /** What is left to write of a copy; there only while it is being written */
    private function progress(string $id): string
    {
        return $this->cluster->directory() . "snapshot-{$id}.progress";
    }
}
