<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CodeIgniter\Events\Events;
use CI4Cluster\Cluster;
use CI4Cluster\Exceptions\ClusterException;
use Throwable;

/**
 * Tables that a node behind a NAT writes too (Config\Cluster::$twoWayTables).
 *
 * They are not replicated to that node through the log. It compares, instead,
 * what it has and what the primary has with what both had at the last round:
 * the difference of each side goes to the other. So the node keeps writing
 * without a connection, needs no triggers on these tables, and also sees what
 * other programs wrote in its database.
 *
 *  - a field changed on one side only: that value wins;
 *  - changed on both: the value of this node wins, and it is logged; in the
 *    columns of twoWaySum the two differences are added;
 *  - the ids are each side's own: rows are paired by the columns named after
 *    the table ("products:barcode+customer");
 *  - columns of twoWayPrivate never leave the node, nor are they written;
 *  - at the first round the node is the source: what only the cluster has goes.
 *
 * Nothing is written in the database of this node until twoWayWrite is set.
 * Many removals at once are held back until confirmed, on either side.
 */
class TwoWay
{
    /** Rows per request */
    private const PAGE = 500;

    private const CHANGES = 200;

    public function __construct(private readonly Cluster $cluster)
    {
    }

    // -------------------------------------------------------- the primary

    public function serve(array $request): array
    {
        $from = (string) ($request['from'] ?? '');

        if (! $this->cluster->isNat($from)) {
            return ['status' => 'refused'];
        }

        if (! $this->cluster->isPrimary()) {
            return ['status' => 'not-primary'];
        }

        $table = (string) ($request['table'] ?? '');

        if (preg_match('/^[A-Za-z0-9_$]{1,64}$/', $table) !== 1) {
            return ['status' => 'refused'];
        }

        $db = $this->cluster->connection();
        $db->resetDataCache();

        if (! $db->tableExists($table, false)) {
            if (($request['op'] ?? '') !== 'define') {
                return ['status' => 'missing'];
            }

            $this->cluster->capture->makeTable((array) ($request['sql'] ?? []));
            $this->cluster->capture->refresh();
            $this->cluster->flush();

            return ['status' => 'ok'];
        }

        $schema = $this->cluster->capture->schema()['tables'][$table] ?? null;

        if ($schema === null || count($schema['keys']) !== 1) {
            return ['status' => $schema === null ? 'not replicated' : 'no single primary key'];
        }

        $key     = $schema['keys'][0];
        $columns = array_values(array_filter((array) ($request['columns'] ?? []), is_string(...)));
        $missing = array_diff($columns, $schema['fields']);

        if ($missing !== [] || $columns === [] || ($request['key'] ?? '') !== $key) {
            return ['status' => 'differs: ' . implode(', ', $missing !== [] ? $missing : [$key])];
        }

        return match ($request['op'] ?? '') {
            'define' => ['status' => 'ok'],
            'rows'   => $this->page($table, $key, $columns, $request),
            'apply'  => $this->take($from, $table, $key, $columns, $request),
            default  => ['status' => 'refused'],
        };
    }

    private function page(string $table, string $key, array $columns, array $request): array
    {
        $this->cluster->flush(); // what other programs wrote moves the position of the log
        $head  = (int) $this->cluster->state()['head'];
        $after = $request['after'] ?? null;

        if ($after === null && ($request['head'] ?? null) === $head) {
            return ['status' => 'same', 'head' => $head];
        }

        $builder = $this->cluster->connection()->table($table)->select([$key, ...$columns])->orderBy($key)->limit(self::PAGE);

        if ($after !== null) {
            $builder->where($key . ' >', $after);
        }

        $rows = [];

        foreach ($builder->get()->getResultArray() as $row) {
            $rows[] = [(string) $row[$key], $this->text(array_intersect_key($row, array_flip($columns)))];
        }

        return ['status' => 'ok', 'head' => $head, 'rows' => $rows, 'more' => count($rows) === self::PAGE];
    }

    /** Puts in the changes of a node, merged with what happened here meanwhile */
    private function take(string $from, string $table, string $key, array $columns, array $request): array
    {
        $batch   = (string) ($request['batch'] ?? '');
        $natural = array_values(array_intersect((array) ($request['natural'] ?? []), $columns));
        $sum     = array_values(array_intersect((array) ($request['sum'] ?? []), $columns));
        $changes = (array) ($request['changes'] ?? []);

        if ($natural === [] || preg_match('/^[a-f0-9]{32}$/', $batch) !== 1) {
            return ['status' => 'refused'];
        }

        // A node that does not know about refused rows must not take one for removed
        $refusals = ($request['refusals'] ?? false) === true;

        return $this->cluster->write(function () use ($from, $table, $key, $columns, $natural, $sum, $changes, $batch, $refusals): array {
            $db = $this->cluster->connection();
            // The application may need to say who writes (audit triggers), on this connection
            Events::trigger('cluster.twoway', $from, $db);
            $mark = ['tbl' => '@' . $from, 'pk_value' => $table];
            // Sent again because the answer was lost: not applied twice
            $done = ($db->table('cluster_rows')->where($mark)->get()->getRowArray()['hash'] ?? '') === $batch;

            $find = function (?string $id, array $row) use ($db, $table, $key, $columns, $natural): ?array {
                if ($id !== null) {
                    $found = $db->table($table)->select([$key, ...$columns])->where($key, $id)->get()->getRowArray();
                } else {
                    $builder = $db->table($table)->select([$key, ...$columns]);

                    foreach ($natural as $column) {
                        $builder->where($column, $this->cluster->replication->decodeRow($row)[$column]);
                    }

                    $found = $builder->orderBy($key)->limit(1)->get()->getRowArray();
                }

                return $found === null ? null : [(string) $found[$key], $this->text(array_intersect_key($found, array_flip($columns)))];
            };

            $results = $conflicts = $refused = [];
            // A refused row must not end the transaction of the others
            $db->transException(false);
            $pending = array_keys($changes);

            // Again as long as something gets through: one row may free the key another waits for
            do {
                $before = count($pending);

                foreach ($pending as $at => $i) {
                    $change = $changes[$i];
                    $id     = isset($change['id']) ? (string) $change['id'] : null;
                    $mine   = isset($change['row']) ? (array) $change['row'] : null;
                    $base   = isset($change['base']) ? (array) $change['base'] : null;
                    $found  = [];

                    if (! $done) {
                        $db->query('SAVEPOINT cluster_row');
                    }

                    try {
                        if ($mine === null) {
                            if (! $done && $id !== null) {
                                $db->table($table)->where($key, $id)->delete();
                            }

                            $current = null;
                        } else {
                            $current = ($id !== null ? $find($id, $mine) : null) ?? ($id === null || $done ? $find(null, $mine) : null);

                            if (! $done) {
                                if ($current === null) {
                                    $db->table($table)->insert($this->cluster->capture->writable($table, $this->cluster->replication->decodeRow($mine)));
                                    $current = [(string) $db->insertID(), $mine];
                                } else {
                                    $merged = $this->merge($id === null ? null : $base, $mine, $current[1], $sum, $found, "{$table} {$current[0]}");

                                    if ($merged !== $current[1]) {
                                        $db->table($table)->where($key, $current[0])->update($this->cluster->capture->writable($table, $this->cluster->replication->decodeRow($merged)));
                                    }
                                }

                                if ($db->transStatus() !== false) {
                                    $current = $find($current[0], $mine);
                                }
                            }
                        }

                        if (! $done && $db->transStatus() === false) {
                            throw new ClusterException((string) ($db->error()['message'] ?? 'refused by the database'));
                        }
                    } catch (Throwable $e) {
                        if ($done || ! $refusals) {
                            throw $e;
                        }

                        $db->query('ROLLBACK TO SAVEPOINT cluster_row');
                        $db->resetTransStatus();
                        $refused[$i] = $e->getMessage();

                        continue;
                    }

                    $results[$i] = $current;
                    $conflicts   = [...$conflicts, ...$found];
                    unset($pending[$at], $refused[$i]);

                    // Sent again: a row that kept its old key was refused then
                    if ($done && $mine !== null && $current !== null
                        && array_intersect_key($current[1], array_flip($natural)) != array_intersect_key($mine, array_flip($natural))) {
                        $refused[$i] = 'not taken the first time';
                    }
                }
            } while ($pending !== [] && count($pending) < $before);

            $db->table('cluster_rows')->where($mark)->delete();
            $db->table('cluster_rows')->insert($mark + ['hash' => $batch]);

            return ['status' => 'ok', 'results' => $results, 'conflicts' => $conflicts, 'refused' => $refused];
        });
    }

    // ------------------------------------------------- the node behind a NAT

    /**
     * One round for every two-way table.
     *
     * @param bool $force also the removals held back for being too many
     * @param bool $wait  for a round already running, instead of leaving it to it
     *
     * @return array{more: bool, tables: array<string, array<string, mixed>>}
     */
    public function sync(bool $force = false, bool $wait = false): array
    {
        $report = ['more' => false, 'tables' => []];
        $state  = $this->cluster->state();

        if ($this->cluster->twoWay() === [] || $state['role'] !== 'replica' || $state['primary_name'] === '') {
            return $report;
        }

        $peer  = $this->cluster->peer($state['primary_name']);
        $until = microtime(true) + $this->cluster->config->jobBudget;
        $lock  = fopen($this->folder() . 'lock', 'c');

        if ($lock === false || ! flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            return $report;
        }

        try {
            foreach ($this->cluster->twoWay() as $table => $natural) {
                $done = ['sent' => 0, 'written' => 0, 'removed' => 0, 'would' => 0, 'held' => 0, 'conflicts' => 0, 'refused' => 0];

                try {
                    $report['more'] = $this->table($peer, $table, $natural, $force, $until, $done) || $report['more'];
                } catch (Throwable $e) {
                    $done['error'] = $e->getMessage();
                    log_message('error', 'cluster: two-way synchronisation of {table}: {message}', ['table' => $table, 'message' => $e->getMessage()]);
                }

                if ($done['held'] > 0) {
                    log_message('warning', 'cluster: {table}: {held} removals are held back; confirm with "php spark cluster:twoway --force"', ['table' => $table] + $done);
                }

                $report['tables'][$table] = $done;
            }
        } finally {
            fclose($lock);
        }

        return $report;
    }

    /** @return bool true = out of time, call again */
    private function table(array $peer, string $table, array $natural, bool $force, float $until, array &$done): bool
    {
        $db = $this->cluster->connection();
        $db->resetDataCache();

        if (! $db->tableExists($table, false)) {
            throw new ClusterException('no such table here');
        }

        $keys = [];

        foreach ($db->getIndexData($table) as $index) {
            if ($index->type === 'PRIMARY') {
                $keys = array_values($index->fields);
            }
        }

        $fields  = $db->getFieldNames($table);
        $columns = array_values(array_filter($fields, fn (string $c): bool => ! in_array($c, $keys, true) && ! $this->matches($this->cluster->config->twoWayPrivate, $table, $c)));
        $sum     = array_values(array_filter($columns, fn (string $c): bool => $this->matches($this->cluster->config->twoWaySum, $table, $c)));

        if (count($keys) !== 1 || $natural === [] || array_diff($natural, $columns) !== []) {
            throw new ClusterException('needs a primary key of one column and, after the name ("table:column"), columns that pair the rows');
        }

        $key     = $keys[0];
        $write   = $this->cluster->config->twoWayWrite;
        $file    = $this->folder() . $table . '.json';
        $saved   = is_file($file) ? json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
        $saved  += ['base' => [], 'theirs' => [], 'head' => null, 'pending' => null, 'columns' => $columns];
        $request = ['table' => $table, 'key' => $key, 'columns' => $columns];
        $keep    = static function () use (&$saved, $file): void {
            file_put_contents($file . '.tmp', json_encode($saved, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX);
            rename($file . '.tmp', $file);
        };

        // Other columns than at the last round: what both had is not comparable
        if ($saved['columns'] !== $columns) {
            $saved = ['base' => [], 'theirs' => [], 'head' => null, 'pending' => null, 'columns' => $columns];
        }

        // Sent before, the answer never came
        if ($saved['pending'] !== null) {
            $this->push($peer, $table, $key, $columns, $natural, $sum, $saved, $done, $keep);
        }

        $theirs = $this->fetch($peer, $request, $saved);

        $mine = [];

        foreach ($db->table($table)->select([$key, ...$columns])->orderBy($key)->get()->getResultArray() as $row) {
            $mine[(string) $row[$key]] = $this->text(array_intersect_key($row, array_flip($columns)));
        }

        $this->pull($table, $key, $natural, $sum, $mine, $theirs, $saved, $force, $write, $done);
        $keep();

        // What differs here from what both had goes to the primary: removals first
        $changes = $added = [];
        $gone    = 0;

        foreach ($saved['base'] as $id => $entry) {
            if (! isset($mine[$id])) {
                $changes[] = ['lid' => (string) $id, 'id' => $entry['r'], 'base' => $entry['row'], 'row' => null];
                $gone++;
            }
        }

        if (! $force && $gone > max(20, (int) (0.3 * count($saved['base'])))) {
            $done['held'] += $gone;
            $changes = [];
        }

        foreach ($mine as $id => $row) {
            $entry = $saved['base'][$id] ?? null;

            if ($entry === null) {
                $added[] = ['lid' => (string) $id, 'id' => null, 'base' => null, 'row' => $row];
            } elseif (! $this->equal($row, $entry['row'])) {
                $changes[] = ['lid' => (string) $id, 'id' => $entry['r'], 'base' => $entry['row'], 'row' => $row];
            }
        }

        // Without writing, a row the cluster has but this node has not paired is never re-added
        $queue = [...$changes, ...$added];

        foreach (array_chunk($queue, self::CHANGES) as $part) {
            if (microtime(true) >= $until) {
                return true;
            }

            $saved['pending'] = ['batch' => bin2hex(random_bytes(16)), 'changes' => $part];
            $keep();
            $this->push($peer, $table, $key, $columns, $natural, $sum, $saved, $done, $keep);
        }

        return false;
    }

    /** The rows of the primary: id => row */
    private function fetch(array $peer, array $request, array &$saved): array
    {
        $rows  = [];
        $after = null;
        $head  = null;

        do {
            $reply = $this->ask($peer, $request + ['op' => 'rows', 'after' => $after, 'head' => $saved['head']]);

            if ($reply['status'] === 'same') {
                return $saved['theirs'];
            }

            if ($reply['status'] === 'missing') {
                $reply = $this->ask($peer, $request + ['op' => 'define', 'sql' => $this->cluster->capture->createStatements($request['table'])]);

                if ($reply['status'] !== 'ok') {
                    throw new ClusterException('the primary cannot make the table: ' . $reply['status']);
                }

                $reply = $this->ask($peer, $request + ['op' => 'rows', 'after' => null, 'head' => null]);
            }

            if ($reply['status'] !== 'ok') {
                throw new ClusterException('the primary answers: ' . $reply['status']);
            }

            $head ??= $reply['head'];

            foreach ($reply['rows'] as [$id, $row]) {
                $rows[$id] = $row;
                $after     = $id;
            }
        } while ($reply['more']);

        $saved['head']   = $head;
        $saved['theirs'] = $rows;

        return $rows;
    }

    /**
     * Pairs the rows of the two sides and brings here what changed there.
     * Changes $mine as it writes.
     */
    private function pull(string $table, string $key, array $natural, array $sum, array &$mine, array $theirs, array &$saved, bool $force, bool $write, array &$done): void
    {
        $first  = $saved['base'] === [];
        $paired = [];

        foreach ($saved['base'] as $id => $entry) {
            $paired[$entry['r']] = (string) $id;
        }

        $name = static fn (array $row): string => json_encode(array_map(static fn (string $c) => $row[$c], $natural));
        $free = [];

        foreach ($mine as $id => $row) {
            if (! isset($saved['base'][$id])) {
                $free[$name($row)][] = (string) $id;
            }
        }

        // Removed there, untouched here
        $removed = [];

        foreach ($saved['base'] as $id => $entry) {
            if (! isset($theirs[$entry['r']]) && isset($mine[$id]) && $this->equal($mine[$id], $entry['row'])) {
                $removed[] = (string) $id;
            }
        }

        if (! $force && count($removed) > max(20, (int) (0.3 * count($mine)))) {
            $done['held'] += count($removed);
        } else {
            foreach ($removed as $id) {
                if (! $write) {
                    $done['would']++;
                } elseif ($this->apply($table, $key, $id, $mine[$id], null) !== null) {
                    unset($saved['base'][$id], $mine[$id]);
                    $done['removed']++;
                }
            }
        }

        $conflicts = [];

        foreach ($theirs as $rid => $row) {
            $rid = (string) $rid;
            $id  = $paired[$rid] ?? null;

            if ($id === null && ($free[$name($row)] ?? []) !== []) {
                // The same row, made on both sides or there before the first round
                $id = array_shift($free[$name($row)]);

                $saved['base'][$id] = ['r' => $rid, 'row' => $row];

                if ($first) {
                    continue; // this node is the source: its values are sent
                }

                $base = null;
            } elseif ($id === null) {
                if ($first) {
                    $saved['base']["gone:{$rid}"] = ['r' => $rid, 'row' => $row]; // only the cluster has it
                } elseif (! $write) {
                    $done['would']++;
                } elseif (($new = $this->apply($table, $key, null, null, $row)) !== null) {
                    $saved['base'][$new] = ['r' => $rid, 'row' => $row];
                    $mine[$new]          = $row;
                    $done['written']++;
                }

                continue;
            } else {
                $base = $saved['base'][$id]['row'];
            }

            if (! isset($mine[$id])) {
                continue; // removed here: sent with the changes
            }

            $merged = $this->merge($base, $mine[$id], $row, $sum, $conflicts, "{$table} {$id}");

            if ($this->equal($merged, $mine[$id])) {
                if ($write) {
                    $saved['base'][$id]['row'] = $row;
                }
            } elseif (! $write) {
                $done['would']++;
            } elseif ($this->apply($table, $key, $id, $mine[$id], $merged) !== null) {
                $saved['base'][$id]['row'] = $row;
                $mine[$id]                 = $merged;
                $done['written']++;
            }
        }

        $done['conflicts'] += count($conflicts);
    }

    /** Sends the pending changes and takes in what the primary made of them */
    private function push(array $peer, string $table, string $key, array $columns, array $natural, array $sum, array &$saved, array &$done, callable $keep): void
    {
        $changes = $saved['pending']['changes'];
        $reply   = $this->ask($peer, [
            'op'      => 'apply', 'table' => $table, 'key' => $key, 'columns' => $columns, 'natural' => $natural, 'sum' => $sum,
            'batch'   => $saved['pending']['batch'],
            'refusals' => true,
            'changes' => array_map(static fn (array $c): array => ['id' => $c['id'], 'base' => $c['base'], 'row' => $c['row']], $changes),
        ]);

        if ($reply['status'] !== 'ok') {
            throw new ClusterException('the primary does not take the changes: ' . $reply['status']);
        }

        foreach ($reply['conflicts'] as $conflict) {
            log_message('warning', 'cluster: changed on both sides, the node\'s value kept: {what}', ['what' => $conflict]);
        }

        $done['conflicts'] += count($reply['conflicts']);
        $conflicts = [];

        foreach ($changes as $i => $change) {
            $id     = $change['lid'];
            $result = $reply['results'][$i] ?? null;

            // Not taken (a key another row has, say): what both had stays, so it is sent again
            if (isset($reply['refused'][$i])) {
                $done['refused']++;
                log_message('warning', 'cluster: {table} {id}: the primary refuses the change: {why}', ['table' => $table, 'id' => (string) $id, 'why' => $reply['refused'][$i]]);

                continue;
            }

            $done['sent']++;

            if ($change['row'] === null || $result === null) {
                unset($saved['base'][$id]);

                continue;
            }

            [$rid, $row] = $result;
            $entry       = ['r' => (string) $rid, 'row' => $change['row']];

            // What the primary added to it comes back here
            if ($this->cluster->config->twoWayWrite) {
                $now = $this->cluster->connection()->table($table)->select($columns)->where($key, $id)->get()->getRowArray();

                if ($now !== null) {
                    $now    = $this->text($now);
                    $merged = $this->merge($change['row'], $now, $row, $sum, $conflicts, '');

                    if ($this->equal($merged, $now) || $this->apply($table, $key, $id, $now, $merged) !== null) {
                        $entry['row'] = $row;
                    }
                }
            }

            $saved['base'][$id] = $entry;
        }

        $saved['pending'] = null;
        $keep();
    }

    /**
     * One write in the database of this node, only if the row is still as read:
     * the application may be writing it right now.
     *
     * @param array|null $was null = a new row
     * @param array|null $row null = remove it
     *
     * @return string|null the id; null = not written, seen again at the next round
     */
    private function apply(string $table, string $key, ?string $id, ?array $was, ?array $row): ?string
    {
        if (! $this->cluster->config->twoWayWrite) {
            return null;
        }

        $db = $this->cluster->connection();
        Events::trigger('cluster.twoway', $this->cluster->state()['primary_name'], $db);
        $db->transBegin();

        try {
            if ($id !== null) {
                $now = $db->query(
                    $db->table($table)->select(array_keys($was))->where($key, $id)->getCompiledSelect() . ($db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : ''),
                )->getRowArray();

                if ($now === null || ! $this->equal($this->text($now), $was)) {
                    $db->transRollback();

                    return null;
                }
            }

            $ok = match (true) {
                $row === null => $db->table($table)->where($key, $id)->delete(),
                $id === null  => $db->table($table)->insert($this->cluster->capture->writable($table, $this->cluster->replication->decodeRow($row))),
                default       => $db->table($table)->where($key, $id)->update($this->cluster->capture->writable($table, $this->cluster->replication->decodeRow($row))),
            };
            $id ??= (string) $db->insertID();

            if ($ok === false || $db->transStatus() === false) {
                throw new ClusterException('the database refused the row: ' . ($db->error()['message'] ?? ''));
            }

            $db->transCommit();

            return $id;
        } catch (Throwable $e) {
            $db->transRollback();
            $db->resetTransStatus();
            log_message('error', 'cluster: two-way: cannot write {table} {id}: {message}', ['table' => $table, 'id' => (string) $id, 'message' => $e->getMessage()]);

            return null;
        }
    }

    // ------------------------------------------------------------- merging

    /**
     * What a row becomes. $base is what both sides had (null = nothing), $mine
     * what the node behind the NAT has, $theirs what the primary has.
     */
    private function merge(?array $base, array $mine, array $theirs, array $sum, array &$conflicts, string $what): array
    {
        $row = [];

        foreach ($mine as $column => $value) {
            $other = $theirs[$column] ?? null;

            if ($base === null) {
                $row[$column] = $value;
            } elseif ($this->same($value, $base[$column] ?? null)) {
                $row[$column] = $other;
            } elseif ($this->same($other, $base[$column] ?? null)) {
                $row[$column] = $value;
            } elseif (in_array($column, $sum, true) && is_numeric($value) && is_numeric($other) && is_numeric($base[$column] ?? null)) {
                $total        = round((float) $other + (float) $value - (float) $base[$column], 6);
                $row[$column] = (string) ($total == (int) $total ? (int) $total : $total);
            } else {
                $row[$column] = $value;

                if (! $this->same($value, $other)) {
                    $conflicts[] = "{$what}.{$column}";
                }
            }
        }

        return $row;
    }

    /** "5" and "5.000" are one number; "007" and "7" are two texts */
    private function same(mixed $a, mixed $b): bool
    {
        return $a === $b || (is_string($a) && is_string($b) && is_numeric($a) && is_numeric($b)
            && (str_contains($a, '.') || str_contains($b, '.')) && abs((float) $a - (float) $b) < 1e-9);
    }

    private function equal(array $a, array $b): bool
    {
        foreach ($a as $column => $value) {
            if (! $this->same($value, $b[$column] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** Values as text, the same whatever the driver returns; binary ones encoded */
    private function text(array $row): array
    {
        return $this->cluster->replication->encodeRow(array_map(static fn ($v): ?string => $v === null ? null : (string) $v, $row));
    }

    /** Patterns "table.column", with "*" */
    private function matches(array $patterns, string $table, string $column): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch(strtolower(trim($pattern)), strtolower("{$table}.{$column}"))) {
                return true;
            }
        }

        return false;
    }

    private function ask(array $peer, array $request): array
    {
        return $this->cluster->replication->send($peer, 'cluster/twoway', $request) + ['status' => 'unknown'];
    }

    private function folder(): string
    {
        $folder = $this->cluster->directory() . 'twoway/';

        if (! is_dir($folder)) {
            mkdir($folder, 0700, true);
        }

        return $folder;
    }
}
