<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CI4Cluster\Exceptions\ClusterException;
use CodeIgniter\I18n\Time;
use Throwable;

/**
 * Which tables are replicated, and how their changes are noticed.
 *
 * The whole database is replicated, except the tables that belong to one node
 * (the cluster's own, the queue, the migrations and Config\Cluster::$localTables).
 * Nothing has to be declared: the tables, their primary keys (a table may
 * have none) and their order
 * (parents before children) are read from the database.
 *
 * Every replicated table gets three triggers. They do two things, for every
 * write, however it is made (model, query builder, plain SQL, another tool):
 *
 *  - on the primary they note the row in cluster_changes, in the same
 *    transaction as the write, so a write that is rolled back leaves no note;
 *  - on a replica they refuse the write: only the cluster itself, while it
 *    applies what the primary sent, may change replicated tables.
 *
 * The notes become log entries in harvest(): each row is read as it is at that
 * moment and logged whole, so replicas go from one consistent state of the
 * primary to the next.
 *
 * Where the database user may not create triggers, the changes are noticed in
 * PHP instead ("queries"): every write query that goes through CodeIgniter
 * marks its table, and harvest() finds the changed rows by comparing the table
 * with the fingerprints of its rows in cluster_rows. Writes of other programs
 * are then found only by the periodic sweep, and replicas do not refuse writes.
 *
 * The structure follows the primary too: a replica creates the tables it
 * misses from the primary's definitions, and takes a full copy when a table
 * it has is defined differently.
 */
class Capture
{
    /** Tables that are never replicated */
    public const LOCAL = ['cluster_state', 'cluster_mode', 'cluster_log', 'cluster_peers', 'cluster_changes', 'cluster_rows', 'queue_jobs', 'queue_jobs_failed', 'migrations', 'cluster_migrations'];

    /** Between the values of a primary key of several columns */
    public const SEPARATOR = "\x1f";

    /** Notes turned into log entries per transaction */
    public const BATCH = 2000;

    private const CACHE = 'cluster_tables';

    /**
     * MySQL: how long the mark of applying() counts. It lives in the connection;
     * should a request die before taking it back on a persistent connection,
     * the triggers work again after this many seconds.
     */
    private const APPLY_SECONDS = 300;

    private const REFUSAL = 'cluster: this node is not the primary';

    /** Open applying() calls: writes of the cluster itself are not noticed */
    public static int $applying = 0;

    private ?array $schema = null;

    /** "queries" mode: tables written by this request, not yet noted */
    private array $dirty = [];

    /** "queries" mode: rows written by this request whose key is known: table => [key => true] */
    private array $touched = [];

    private bool $registered = false;

    private bool $busy = false;

    /** Tables that had no trigger at all before the last install() */
    private array $created = [];

    /** Character set and collation of cluster_rows, once read */
    private ?array $rowsCollation = null;

    /** Collations of the primary => what this server uses for them */
    private array $collations = [];

    /** The last harvest() met a table with other columns than remembered */
    private bool $outdated = false;

    public function __construct(private readonly Cluster $cluster)
    {
    }

    // -------------------------------------------------------------- schema

    /**
     * The replicated tables, parents before children, as read from the database.
     *
     * @return array{tables: array<string, array{keys: list<string>, unique: list<list<string>>, ordered: bool, compare: list<string>, shape: string}>, parents: array<string, list<string>>, mode: string, signature: string, fingerprint: string}
     */
    public function schema(bool $fresh = false): array
    {
        if (! $fresh) {
            $this->schema ??= cache(self::CACHE);

            if (is_array($this->schema)) {
                return $this->schema;
            }
        }

        $db     = $this->cluster->connection();
        $prefix = $db->getPrefix();
        $db->resetDataCache();
        $local  = $this->local();
        $tables = $parents = [];
        $views  = $this->views();

        foreach ($db->listTables() as $real) {
            $name = substr($real, strlen($prefix));

            if (($prefix !== '' && ! str_starts_with($real, $prefix)) || in_array($name, $local, true) || str_starts_with($real, 'sqlite_') || isset($views[$real])) {
                continue;
            }

            $keys = $unique = [];

            foreach ($db->getIndexData($name) as $index) {
                if ($index->type === 'PRIMARY') {
                    $keys = array_values($index->fields);
                } elseif ($index->type === 'UNIQUE') {
                    $unique[] = array_values($index->fields);
                }
            }

            $shape = $fields = $ranges = [];

            foreach ($db->getFieldData($name) as $field) {
                $type     = strtolower((string) $field->type);
                $fields[] = $field->name;
                // The display width of integers differs between server versions
                $shape[] = [$field->name, $type, str_contains($type, 'int') ? null : $field->max_length, (bool) ($field->nullable ?? false)];

                // Can the table be read in portions, in the order of this column? Not if it
                // sorts in another way than it compares (ENUM, SET), or may be NULL
                if (preg_match('/int/', $type) === 1 || (preg_match('/^(char|varchar|binary|varbinary|decimal|date|datetime)\b/', $type) === 1 && empty($field->nullable))) {
                    $ranges[] = $field->name;
                }
            }

            // An update of only volatile columns is not worth replicating: then the
            // trigger compares the others
            $volatile       = array_intersect($fields, $this->cluster->config->volatileColumns);
            $tables[$name]  = [
                'keys'    => $keys,
                'unique'  => array_values(array_filter($unique, static fn (array $u): bool => $u !== $keys && array_diff($u, $fields) === [])),
                'ordered' => $keys !== [] && array_diff($keys, $ranges) === [],
                'compare' => $volatile === [] ? [] : array_values(array_diff($fields, $volatile)),
                'columns' => array_values(array_diff($fields, $volatile)),
                'fields'  => $fields,
                'cols'    => array_combine($fields, array_map(static fn (array $c): string => sha1(json_encode($c)), $shape)),
                'shape'   => sha1(json_encode([$shape, $keys])),
                // Apart from the shape: an index alone must not send the table's rows again
                'indexes' => $this->indexes($real),
            ];
            $parents[$name] = [];

            foreach ($db->getForeignKeyData($name) as $key) {
                $parents[$name][] = substr((string) $key->foreign_table_name, strlen($prefix));
            }
        }

        // Parents first; tables that depend on each other in a circle come last
        $ordered = [];
        ksort($tables);

        while (count($ordered) < count($tables)) {
            $placed = false;

            foreach ($tables as $name => $info) {
                $waiting = array_filter($parents[$name], static fn (string $p): bool => $p !== $name && isset($tables[$p]) && ! isset($ordered[$p]));

                if (! isset($ordered[$name]) && $waiting === []) {
                    $ordered[$name] = $info;
                    $placed         = true;
                }
            }

            if (! $placed) {
                $ordered += $tables;
            }
        }

        $this->schema = [
            'tables'      => $ordered,
            'parents'     => $parents,
            'mode'        => $this->mode(),
            'signature'   => $this->signature(),
            'fingerprint' => sha1(json_encode(array_map(static fn (array $t): string => $t['shape'], $tables))),
        ];
        cache()->save(self::CACHE, $this->schema, DAY);

        return $this->schema;
    }

    /**
     * Tables that stay on their node: the cluster's own, the queue, the
     * migrations list, what Shield notes about login attempts, database
     * sessions, Config\Cluster::$localTables and, behind a NAT, $natExcludeTables.
     *
     * @return list<string>
     */
    public function local(): array
    {
        $local = [...self::LOCAL, ...$this->cluster->config->localTables, ...$this->cluster->excludedTables()];

        if (class_exists(\Config\Auth::class)) {
            $shield = config('Auth')->tables;
            $local  = [...$local, $shield['logins'] ?? 'auth_logins', $shield['token_logins'] ?? 'auth_token_logins'];
        }

        $session = config('Session');

        if ($session !== null && str_contains((string) $session->driver, 'DatabaseHandler')) {
            $local[] = (string) $session->savePath;
        }

        return array_values(array_unique($local));
    }

    /** Changes whenever a table, a column, an index or a trigger of the database does: a few queries */
    private function signature(): string
    {
        $db   = $this->cluster->connection();
        $rows = $this->mysql()
            ? [
                $db->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION')->getResultArray(),
                $db->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME')->getResultArray(),
                $db->query('SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SUB_PART, INDEX_TYPE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX')->getResultArray(),
            ]
            : $db->query("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY type, name")->getResultArray();

        return sha1(json_encode([$rows, $this->local(), $this->cluster->config->volatileColumns]));
    }

    /**
     * When the database changed (a table is new, altered, made again or
     * gone), brings the triggers up to date and, on the primary, notes the
     * change: the definition goes into the log, followed by the rows of the
     * table, so replicas make the same change without a full copy.
     *
     * @return list<string> tables whose definition was noted
     */
    public function refresh(): array
    {
        // Out of the cluster: its tables are its own, without triggers
        if ($this->cluster->state()['role'] === 'none') {
            return [];
        }

        $known = cache(self::CACHE);

        if (is_array($known) && $known['signature'] === $this->signature()) {
            return [];
        }

        $this->install();

        if (! is_array($known) || $this->cluster->state()['role'] !== 'primary') {
            return [];
        }

        $tables  = $this->schema()['tables'];
        $changed = array_keys($this->created);

        // A unique index may refuse rows the replicas still have: such a table is
        // made again there. What was cached by an older version names no indexes.
        $unique = static fn (?array $old, array $new): bool => isset($old['indexes']) && $old['unique'] !== $new['unique'];

        foreach ($tables as $table => $info) {
            $old = $known['tables'][$table] ?? null;

            if (($old['shape'] ?? '') !== $info['shape'] || $unique($old, $info)) {
                $changed[] = $table;
            }
        }

        $changed = array_values(array_unique($changed));
        $added   = [];

        // Only new columns, the rest untouched: the replicas add them too, no row is sent again
        foreach ($changed as $i => $table) {
            $old = $known['tables'][$table] ?? null;
            $new = $tables[$table];

            if ($old === null || isset($this->created[$table]) || ! isset($old['cols']) || $old['keys'] !== $new['keys'] || $unique($old, $new)
                || array_diff_assoc($old['cols'], $new['cols']) !== [] || strlen($list = implode(',', array_keys(array_diff_key($new['cols'], $old['cols'])))) > 255 || $list === '') {
                continue;
            }

            $added[$table] = $list;
            unset($changed[$i]);
        }

        $changed = array_values($changed);

        // Other indexes only: the replicas make the same ones, no row is sent again
        foreach ($tables as $table => $info) {
            $old = $known['tables'][$table] ?? null;

            if (! isset($added[$table]) && ! in_array($table, $changed, true) && isset($old['indexes']) && $old['indexes'] !== $info['indexes']) {
                $added[$table] = '';
            }
        }

        $gone    = array_values(array_diff(array_keys($known['tables']), array_keys($tables)));
        $db      = $this->cluster->connection();

        $this->cluster->transaction(function () use ($db, $changed, $gone, $added): void {
            foreach ($added as $table => $list) {
                $db->table('cluster_changes')->insert(['op' => 'a', 'tbl' => $table, 'pk_value' => $list]);
                if ($list !== '') {
                    $this->markFilled($table, explode(',', $list));
                }
            }

            foreach ([...$changed, ...$gone] as $table) {
                $db->table('cluster_changes')->insert(['op' => 's', 'tbl' => $table, 'pk_value' => '']);
            }

            foreach ($changed as $table) {
                $this->markAll($table);
            }

            if ($gone !== []) {
                $db->table('cluster_rows')->whereIn('tbl', $gone)->delete();
            }
        });

        return $changed;
    }


    /** @return list<string> */
    public function tables(): array
    {
        return array_keys($this->schema()['tables']);
    }

    // ------------------------------------------------------------ triggers

    /**
     * Makes the triggers match the tables: creates the missing ones, replaces
     * those whose table changed, removes those of tables no longer replicated.
     * A new trigger is created before the old one is dropped, so that no write
     * goes unnoticed in between.
     *
     * @return int triggers created
     */
    public function install(bool $fresh = true): int
    {
        $schema = $this->schema($fresh);
        $this->created = [];

        $back = $schema['mode'] === 'queries';

        if ($back && ($this->cluster->config->capture !== 'auto' || ! $this->allowed())) {
            return $this->withoutTriggers();
        }

        try {
            // Triggers from now on: what was written before them is still found by comparison
            if ($back) {
                $this->note(true);
            }

            $created = $this->withTriggers($schema);

            if ($back) {
                $this->schema(true); // remembers the other mode
            }

            return $created;
        } catch (ClusterException $e) {
            if ($this->cluster->config->capture !== 'auto') {
                throw $e;
            }

            log_message('warning', 'cluster: {message} Changes will be noticed in PHP instead.', ['message' => $e->getMessage()]);

            return $this->withoutTriggers();
        }
    }

    /**
     * How changes are noticed: "triggers" or "queries". Config\Cluster::$capture
     * decides; with "auto" it is what the last install() found possible.
     */
    public function mode(): string
    {
        $wanted = $this->cluster->config->capture;

        if ($wanted === 'triggers' || $wanted === 'queries') {
            return $wanted;
        }

        try {
            $row = $this->cluster->connection()->table('cluster_mode')->select('capture')->where('id', 1)->get()->getRowArray();
        } catch (Throwable) {
            $row = null;
        }

        return ($row['capture'] ?? '') === 'queries' ? 'queries' : 'triggers';
    }

    /** May this database user create triggers now? Tried on a table of the cluster */
    private function allowed(): bool
    {
        $db   = $this->cluster->connection();
        $name = $this->quote('cluster_try_' . bin2hex(random_bytes(4)));
        $on   = $this->quote($db->getPrefix() . 'cluster_rows');

        try {
            return $db->query("CREATE TRIGGER {$name} AFTER DELETE ON {$on} FOR EACH ROW " . ($this->mysql() ? 'SET @cluster_try = 1' : 'BEGIN SELECT 1; END')) !== false
                && $db->query("DROP TRIGGER {$name}") !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /** "queries": no triggers; the fingerprints start from the rows as they are */
    private function withoutTriggers(): int
    {
        $db    = $this->cluster->connection();
        $first = ($db->table('cluster_mode')->select('capture')->where('id', 1)->get()->getRowArray()['capture'] ?? '') !== 'queries';

        foreach (array_keys($this->triggers()) as $name) {
            try {
                $db->query('DROP TRIGGER IF EXISTS ' . $this->quote($name));
            } catch (Throwable) {
                // left by an earlier attempt; without the right to drop it stays
            }
        }

        if ($first) {
            $db->table('cluster_mode')->where('id', 1)->update(['capture' => 'queries']);
            $this->schema(true);
            $this->baseline();
        }

        $this->schema['signature'] = $this->signature();
        cache()->save(self::CACHE, $this->schema, DAY);

        return 0;
    }

    private function withTriggers(array $schema): int
    {
        $existing = $this->triggers();
        $wanted   = [];
        $created  = 0;
        $had      = array_flip($existing);
        $prefix   = $this->cluster->connection()->getPrefix();
        $this->created = [];

        foreach ($schema['tables'] as $table => $info) {
            foreach (['i', 'u', 'd'] as $event) {
                $body = $this->body($table, $info, $event);
                $name = $this->name($table, $event, $body);
                $wanted[$name] = true;

                if (! isset($existing[$name])) {
                    $this->create($name, $table, $event, $body);

                    // Not a trigger replaced by a newer one: the table had none
                    if (! isset($had[$prefix . $table])) {
                        $this->created[$table] = true;
                    }
                    $created++;
                }
            }
        }

        foreach (array_keys(array_diff_key($existing, $wanted)) as $old) {
            $this->cluster->connection()->query('DROP TRIGGER IF EXISTS ' . $this->quote($old));
        }

        // "auto" goes on with triggers, also after a time without them
        $this->cluster->connection()->table('cluster_mode')->where('id', 1)->where('capture', 'queries')->update(['capture' => 'triggers']);

        // Remembered together with the triggers as they are now
        $this->schema['signature'] = $this->signature();
        cache()->save(self::CACHE, $this->schema, DAY);

        return $created;
    }

    /** Removes all triggers of the cluster */
    public function remove(): void
    {
        foreach (array_keys($this->triggers()) as $name) {
            $this->cluster->connection()->query('DROP TRIGGER IF EXISTS ' . $this->quote($name));
        }

        cache()->delete(self::CACHE);
        $this->schema = null;
    }

    public function triggerCount(): int
    {
        return count($this->triggers());
    }

    /**
     * listTables() names views too; they are the application's, not replicated.
     *
     * @return array<string, int> by real name
     */
    public function views(): array
    {
        $rows = $this->cluster->connection()->query($this->mysql()
            ? "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW'"
            : "SELECT name FROM sqlite_master WHERE type = 'view'")->getResultArray();

        return array_flip(array_column($rows, 'name'));
    }

    /** @return array<string, string> the cluster's triggers on the tables of this application: name => table */
    private function triggers(): array
    {
        $db   = $this->cluster->connection();
        $rows = $db->query($this->mysql()
            ? "SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS tbl FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'cluster\\_%'"
            : "SELECT name, tbl_name AS tbl FROM sqlite_master WHERE type = 'trigger' AND name LIKE 'cluster\\_%' ESCAPE '\\'")->getResultArray();
        $mine = [];

        foreach ($rows as $row) {
            if ($db->getPrefix() === '' || str_starts_with((string) $row['tbl'], $db->getPrefix())) {
                $mine[(string) $row['name']] = (string) $row['tbl'];
            }
        }

        return $mine;
    }

    /** The name carries a fingerprint of the trigger: a changed table gives another name */
    private function name(string $table, string $event, string $body): string
    {
        $real = $this->cluster->connection()->getPrefix() . $table;
        $name = "cluster_{$event}_" . substr(sha1($body), 0, 8) . '_';

        return $name . (strlen($name . $real) <= 64 ? $real : md5($real));
    }

    private function create(string $name, string $table, string $event, string $body): void
    {
        $db    = $this->cluster->connection();
        $words = ['i' => 'INSERT', 'u' => 'UPDATE', 'd' => 'DELETE'];

        try {
            $db->query('CREATE TRIGGER ' . $this->quote($name) . " AFTER {$words[$event]} ON " . $this->quote($db->getPrefix() . $table) . ' FOR EACH ROW ' . $body);
        } catch (Throwable $e) {
            // Another request of this node created it meanwhile
            if (stripos($e->getMessage(), 'already exist') !== false) {
                return;
            }

            throw new ClusterException(
                "Cannot create the trigger on \"{$table}\": {$e->getMessage()}. The database user needs the TRIGGER privilege; "
                . 'where binary logging is on, the hosting must also allow triggers (log_bin_trust_function_creators).',
            );
        }
    }

    /**
     * What a trigger does. On UPDATE, when the table has volatile columns,
     * only a change of the other columns counts. The mode is read from
     * cluster_mode, a table the cluster locks only to change the role, so
     * application writes never wait for the cluster's own work.
     */
    private function body(string $table, array $info, string $event): string
    {
        $prefix  = $this->cluster->connection()->getPrefix();
        $mode    = $this->quote($prefix . 'cluster_mode');
        $changes = $this->quote($prefix . 'cluster_changes');
        $literal = "'" . str_replace("'", "''", $table) . "'";
        $mysql   = $this->mysql();
        $same    = $mysql ? '<=>' : 'IS';
        $changed = $event !== 'u' || $info['compare'] === []
            ? null
            : 'NOT (' . implode(' AND ', array_map(fn (string $c): string => 'OLD.' . $this->quote($c) . " {$same} NEW." . $this->quote($c), $info['compare'])) . ')';
        // Without a primary key only the table is noted; its rows are compared
        $keyless = $info['keys'] === [];
        $old     = $keyless ? "''" : $this->key($info['keys'], 'OLD');
        $new     = $keyless ? "''" : $this->key($info['keys'], 'NEW');
        [$gone, $kept] = $keyless ? ['t', 't'] : ['d', 'u'];

        if ($mysql) {
            $note = static fn (string $op, string $value): string => "INSERT INTO {$changes} (op, tbl, pk_value) VALUES ('{$op}', {$literal}, {$value}); ";

            return "BEGIN DECLARE cluster_role VARCHAR(10) DEFAULT ''; "
                . 'IF (@cluster_applying IS NULL OR @cluster_applying < UNIX_TIMESTAMP() - ' . self::APPLY_SECONDS . ')' . ($changed === null ? '' : " AND {$changed}") . ' THEN '
                . "SELECT role INTO cluster_role FROM {$mode} WHERE id = 1; "
                . "IF cluster_role <> 'primary' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '" . self::REFUSAL . "'; END IF; "
                . ($event === 'd' ? $note($gone, $old) : $note($kept, $new))
                . ($event === 'u' && ! $keyless ? "IF NOT ({$old} <=> {$new}) THEN " . $note('d', $old) . 'END IF; ' : '')
                . 'END IF; END';
        }

        $note = static fn (string $op, string $value, string $and = ''): string => "INSERT INTO {$changes} (op, tbl, pk_value) SELECT '{$op}', {$literal}, {$value} FROM {$mode} WHERE id = 1 AND applying = 0 AND role = 'primary'{$and}; ";

        return ($changed === null ? '' : "WHEN {$changed} ")
            . "BEGIN SELECT RAISE(ABORT, '" . self::REFUSAL . "') WHERE NOT EXISTS (SELECT 1 FROM {$mode} WHERE id = 1 AND (role = 'primary' OR applying = 1)); "
            . ($event === 'd' ? $note($gone, $old) : $note($kept, $new))
            . ($event === 'u' && ! $keyless ? $note('d', $old, " AND NOT ({$old} IS {$new})") : '')
            . 'END';
    }

    /** The value of the primary key as one text, in SQL */
    private function key(array $keys, string $row): string
    {
        $columns = array_map(fn (string $key): string => $row . '.' . $this->quote($key), $keys);

        if (count($columns) === 1) {
            return $columns[0];
        }

        return $this->mysql() ? 'CONCAT_WS(CHAR(31), ' . implode(', ', $columns) . ')' : implode(' || char(31) || ', $columns);
    }

    /**
     * Runs $work as the cluster itself: the triggers let its writes pass and
     * note nothing. Call inside a transaction.
     */
    public function applying(callable $work): mixed
    {
        $db = $this->cluster->connection();
        self::$applying++;

        if ($this->schema()['mode'] === 'queries') {
            try {
                return $work();
            } finally {
                self::$applying--;
            }
        }

        $on = $this->mysql() ? 'SET @cluster_applying = UNIX_TIMESTAMP()' : 'UPDATE ' . $this->quote($db->getPrefix() . 'cluster_mode') . ' SET applying = 1 WHERE id = 1';

        $db->query($on);

        try {
            return $work();
        } finally {
            self::$applying--;
            $db->query($this->mysql() ? 'SET @cluster_applying = NULL' : str_replace('applying = 1', 'applying = 0', $on));
        }
    }

    private function mysql(): bool
    {
        return match ($this->cluster->connection()->DBDriver) {
            'MySQLi'  => true,
            'SQLite3' => false,
            default   => throw new ClusterException('The cluster needs MySQL or MariaDB.'),
        };
    }

    private function quote(string $name): string
    {
        return $this->mysql() ? '`' . str_replace('`', '``', $name) . '`' : '"' . str_replace('"', '""', $name) . '"';
    }

    // --------------------------------------------------------------- notes

    /** Forgets the notes: after a full copy they are about rows that no longer matter */
    public function forget(): void
    {
        $this->cluster->connection()->table('cluster_changes')->where('id >', 0)->delete();
    }

    /** Are there changes not yet in the log? */
    public function pending(): bool
    {
        return $this->cluster->connection()->table('cluster_changes')->select('id')->limit(1)->get()->getRowArray() !== null;
    }

    /**
     * Notes every row of a table as changed (data older than its triggers).
     */
    public function markAll(string $table): void
    {
        $info = $this->schema()['tables'][$table] ?? throw new ClusterException("Table \"{$table}\" is not replicated.");
        $db   = $this->cluster->connection();

        // Without fingerprints every row of the table counts as changed
        if ($this->schema()['mode'] === 'queries' || $info['keys'] === []) {
            $db->table('cluster_rows')->where('tbl', $table)->delete();
            $db->table('cluster_changes')->insert(['op' => 't', 'tbl' => $table, 'pk_value' => '']);

            return;
        }

        $db->query(
            'INSERT INTO ' . $this->quote($db->getPrefix() . 'cluster_changes') . " (op, tbl, pk_value) SELECT 'u', ?, " . $this->key($info['keys'], 't')
            . ' FROM ' . $this->quote($db->getPrefix() . $table) . ' t',
            [$table],
        );
    }

    /**
     * Notes the rows with something else than the default in new columns. Where
     * triggers compare columns (see body()), those from before the change did not
     * know the new ones: a migration that adds a column and fills it left no note.
     *
     * @param list<string> $columns
     */
    private function markFilled(string $table, array $columns): void
    {
        $schema = $this->schema();
        $info   = $schema['tables'][$table];

        if ($schema['mode'] === 'queries' || $info['compare'] === [] || $info['keys'] === []) {
            return; // noted already: by comparing rows, or by triggers that do not look at columns
        }

        $db     = $this->cluster->connection();
        $filled = [];

        foreach ($db->getFieldData($table) as $field) {
            if (! in_array($field->name, $columns, true)) {
                continue;
            }

            $column  = 't.' . $this->quote($field->name);
            $default = $field->default === null || strcasecmp((string) $field->default, 'NULL') === 0 ? null : (string) $field->default;

            if ($default === null && ! empty($field->nullable)) {
                $filled[] = "{$column} IS NOT NULL";
            } elseif ($default !== null && preg_match('/[()]|^current_/i', $default) !== 1) {
                $default  = preg_replace("/^'(.*)'$/s", '$1', $default);
                $filled[] = "({$column} IS NULL OR {$column} <> " . $db->escape($default) . ')';
            } else {
                $this->markAll($table); // the default is not known here

                return;
            }
        }

        $db->query(
            'INSERT INTO ' . $this->quote($db->getPrefix() . 'cluster_changes') . " (op, tbl, pk_value) SELECT 'u', ?, " . $this->key($info['keys'], 't')
            . ' FROM ' . $this->quote($db->getPrefix() . $table) . ' t WHERE ' . implode(' OR ', $filled),
            [$table],
        );
    }

    /**
     * Turns notes into log entries: every noted row as it is now. Call inside
     * Cluster::transaction(), on the primary.
     *
     * Rows that are gone come first (children before parents), then rows that
     * exist (parents before children), so that a replica never meets a missing
     * parent or a taken unique value. A run that stops at BATCH leaves the rest
     * for the next one, which continues in the same order.
     *
     * Nothing is taken while a noted table is not as remembered (see outdated()):
     * its rows would be logged before the change of its structure, and replicas
     * would lose the values of the columns they do not have yet.
     *
     * @return int notes taken (BATCH means there may be more)
     */
    public function harvest(): int
    {
        $db     = $this->cluster->connection();
        $counts = $db->table('cluster_changes')->select('op, tbl, COUNT(*) AS n')->groupBy('op, tbl')->get()->getResultArray();

        if ($counts === []) {
            return 0;
        }

        $tables = $this->schema()['tables'];

        $this->outdated = $this->changed(array_values(array_unique(array_column($counts, 'tbl'))), $tables);

        if ($this->outdated) {
            return 0;
        }

        $present = [];

        foreach ($counts as $row) {
            $present[$row['op']][$row['tbl']] = true;
        }

        $before = 0;

        // Definitions first: a table must exist before its rows arrive
        if (isset($present['s']) || isset($present['a'])) {
            $before += $this->define(array_keys($present['s'] ?? []), $tables);
        }

        // Tables whose rows are found by comparison
        if (isset($present['t']) || isset($present['k'])) {
            $count = $this->compare(array_keys($present['t'] ?? []), $tables);

            if ($count >= self::BATCH) {
                return $count;
            }

            $before += $count;
        }

        $entries = $taken = [];
        $names   = array_keys($tables);

        foreach (['d' => array_reverse($names), 'u' => $names] as $op => $order) {
            foreach ($order as $table) {
                if (! isset($present[$op][$table]) || count($taken) >= self::BATCH) {
                    continue;
                }

                $notes = $db->table('cluster_changes')->where('op', $op)->where('tbl', $table)->orderBy('id')
                    ->limit(self::BATCH - count($taken))->get()->getResultArray();
                $keys   = $tables[$table]['keys'];
                $values = array_values(array_unique(array_map(static fn (array $n): string => (string) $n['pk_value'], $notes)));
                $taken  = [...$taken, ...array_column($notes, 'id')];

                foreach ($this->rows($table, $keys, $values) as $value => $row) {
                    // A note about a row in the other state is covered by the note of the other kind
                    if (($row === null) !== ($op === 'd')) {
                        continue;
                    }

                    $entries[] = [
                        'tbl' => $table, 'pk' => implode(',', $keys), 'pk_value' => (string) $value, 'op' => $op === 'd' ? 'delete' : 'upsert',
                        'payload' => $row === null ? null : json_encode($this->cluster->replication->encodeRow($row), JSON_THROW_ON_ERROR),
                    ];
                }
            }

            // Notes of tables that are no longer replicated
            if (count($taken) < self::BATCH && ($gone = array_keys(array_diff_key($present[$op] ?? [], $tables))) !== []) {
                $db->table('cluster_changes')->where('op', $op)->whereIn('tbl', $gone)->delete();
            }

            // Rows that exist are logged only after all that are gone
            if (count($taken) >= self::BATCH) {
                break;
            }
        }

        $this->log($entries);

        // Exactly the notes that were read: others may have been committed meanwhile
        foreach (array_chunk($taken, 500) as $ids) {
            $db->table('cluster_changes')->whereIn('id', $ids)->delete();
        }

        return $before + count($taken);
    }

    /** Did the last harvest() stop because the structure changed? Then refresh() comes first */
    public function outdated(): bool
    {
        return $this->outdated;
    }

    /** Has one of these tables other columns than remembered, or is it new, or gone? */
    private function changed(array $names, array $tables): bool
    {
        $db    = $this->cluster->connection();
        $names = array_values(array_filter(array_diff($names, $this->local()), fn (string $name): bool => ! $this->cluster->excludes($name)));

        if ($names === []) {
            return false;
        }

        $sql = $this->mysql()
            ? 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ? ORDER BY TABLE_NAME, ORDINAL_POSITION'
            : "SELECT m.name AS t, p.name AS c FROM sqlite_master m, pragma_table_info(m.name) p WHERE m.type = 'table' AND m.name IN ? ORDER BY m.name, p.cid";
        $now = array_fill_keys($names, []);

        foreach ($db->query($sql, [array_map($db->prefixTable(...), $names)])->getResultArray() as $row) {
            $now[substr((string) $row['t'], strlen($db->getPrefix()))][] = $row['c'];
        }

        foreach ($names as $name) {
            if ($now[$name] !== ($tables[$name]['fields'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /** Appends entries to the log, numbered and chained */
    private function log(array $entries): void
    {
        $state = $this->cluster->state();
        $head  = $state['head'];
        $hash  = $head > 0 ? (string) ($this->cluster->replication->entry($head)['hash'] ?? '') : '';
        $now   = Time::now('UTC')->toDateTimeString();

        foreach ($entries as $i => $entry) {
            $entry += ['seq' => ++$head, 'epoch' => $state['epoch'], 'created_at' => $now];
            $entry['hash'] = $hash = $this->cluster->replication->chain($hash, $entry);
            $entries[$i]   = $entry;
        }

        foreach (array_chunk($entries, 200) as $part) {
            $this->cluster->replication->store($part);
        }

        if ($entries !== []) {
            $this->cluster->setState(['head' => $head]);
        }
    }

    // ------------------------------------------------- without triggers

    /**
     * "queries" mode: called for every write query of the application. Only
     * remembers the table; noting it in the database here would change what
     * the application reads next (insertID(), affectedRows()).
     */
    public function seen(object $query): void
    {
        if ($this->busy || self::$applying > 0 || $query->db !== $this->cluster->connection()) {
            return;
        }

        $this->busy = true;

        try {
            $schema = $this->schema();

            if ($schema['mode'] !== 'queries' || preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE|TRUNCATE)\s+(?:LOW_PRIORITY\s+|DELAYED\s+|HIGH_PRIORITY\s+|IGNORE\s+|OR\s+\w+\s+)*(?:INTO\s+|FROM\s+|TABLE\s+)?[`"]?(\w+)/i', (string) $query->getQuery(), $match) !== 1) {
                return;
            }

            $prefix = $this->cluster->connection()->getPrefix();
            $table  = $prefix !== '' && str_starts_with($match[2], $prefix) ? substr($match[2], strlen($prefix)) : $match[2];

            if (! isset($schema['tables'][$table])) {
                return;
            }

            if (! $this->registered) {
                $this->registered = true;
                register_shutdown_function(function (): void {
                    try {
                        $this->note();
                    } catch (Throwable) {
                        // the sweep finds these changes
                    }
                });
            }

            $verb  = strtoupper($match[1]);
            $exact = $this->exact($verb, $schema['tables'][$table], (string) $query->getQuery(), $query->db);

            if ($exact === null) {
                $this->dirty[$table] = true;
            } else {
                $this->touched[$table] = ($this->touched[$table] ?? []) + array_fill_keys($exact, true);
            }

            // Anything but an INSERT can reach other tables through foreign keys
            if ($verb !== 'INSERT') {
                $reach = [$table => true];

                do {
                    $before = count($reach);

                    foreach ($schema['parents'] as $child => $parents) {
                        if (isset($schema['tables'][$child]) && ! isset($reach[$child]) && array_intersect_key(array_flip($parents), $reach) !== []) {
                            $reach[$child]       = true;
                            $this->dirty[$child] = true;
                        }
                    }
                } while (count($reach) > $before);
            }
        } catch (Throwable) {
            // not installed yet
        } finally {
            $this->busy = false;
        }
    }

    /**
     * The rows a statement wrote, when that can be told from the statement:
     * an INSERT that got its id from the database, or an UPDATE or DELETE by
     * primary key. Null means the table has to be compared.
     *
     * @return list<string>|null
     */
    private function exact(string $verb, array $info, string $sql, object $db): ?array
    {
        if (count($info['keys']) !== 1) {
            return null;
        }

        if ($verb === 'INSERT') {
            $id    = (int) $db->insertID();
            $count = (int) $db->affectedRows();

            if ($id < 1 || $count < 1 || $count > 1000 || preg_match('/\b(SELECT|DUPLICATE|CONFLICT)\b/i', $sql) === 1) {
                return null;
            }

            // MySQL reports the first id of a multi-row insert, the test engine the last
            $first = $this->mysql() ? $id : $id - $count + 1;

            return array_map(strval(...), range($first, $first + $count - 1));
        }

        $key = preg_quote($info['keys'][0], '/');

        if (($verb !== 'UPDATE' && $verb !== 'DELETE') || preg_match('/\bSET\b.*(?<!\w)' . $key . '[`"]?\s*=.*\bWHERE\b/is', $sql) === 1
            || preg_match('/\bWHERE\s+(?:[`"]?\w+[`"]?\.)?[`"]?' . $key . '[`"]?\s*(?:=\s*(\'?)([\w.-]+)\1|IN\s*\(([^()]+)\))\s*;?\s*$/i', $sql, $match) !== 1) {
            return null;
        }

        return ($match[2] ?? '') !== '' ? [$match[2]] : array_map(static fn (string $v): string => trim($v, " '\""), explode(',', $match[3]));
    }

    /**
     * "queries" mode: writes down the tables this request changed (or all of
     * them: the sweep), in the transaction that is open, if any.
     */
    public function note(bool $all = false): void
    {
        $tables = $all ? $this->tables() : array_keys($this->dirty);
        $notes  = array_map(static fn (string $t): array => ['op' => 't', 'tbl' => $t, 'pk_value' => ''], $tables);

        foreach (array_diff_key($this->touched, array_flip($tables)) as $table => $keys) {
            foreach (array_keys($keys) as $key) {
                $notes[] = ['op' => 'k', 'tbl' => $table, 'pk_value' => (string) $key];
            }
        }

        if ($notes === [] || $this->schema()['mode'] !== 'queries') {
            return;
        }

        $this->dirty = $this->touched = [];
        $this->busy  = true;

        try {
            if ($this->cluster->state()['role'] === 'primary') {
                $this->cluster->connection()->table('cluster_changes')->insertBatch($notes);
            }
        } finally {
            $this->busy = false;
        }
    }

    /**
     * The fingerprints (of all tables in "queries" mode, otherwise of those
     * without a primary key) become those of the rows as they are, and nothing
     * is logged. At installation and when a node becomes primary.
     */
    public function baseline(): void
    {
        $queries = $this->schema()['mode'] === 'queries';

        $db   = $this->cluster->connection();
        $rows = $this->quote($db->getPrefix() . 'cluster_rows');
        $db->table('cluster_rows')->where('tbl !=', '')->delete();

        foreach ($this->schema()['tables'] as $table => $info) {
            $real = $this->quote($db->getPrefix() . $table);

            if ($info['keys'] === []) {
                $db->query("INSERT INTO {$rows} (tbl, pk_value, hash) SELECT ?, h, COUNT(*) FROM (SELECT " . $this->hash($info) . " AS h FROM {$real} t) x GROUP BY h", [$table]);
            } elseif ($queries) {
                $db->query("INSERT INTO {$rows} (tbl, pk_value, hash) SELECT ?, " . $this->key($info['keys'], 't') . ', ' . $this->hash($info) . " FROM {$real} t", [$table]);
            }
        }
    }

    /** The fingerprint of a row, in SQL: its columns, volatile ones left out */
    private function hash(array $info, string $alias = 't.'): string
    {
        if ($this->mysql()) {
            return 'MD5(CONCAT_WS(CHAR(31), ' . implode(', ', array_map(fn (string $c): string => 'COALESCE(CAST(' . $alias . $this->quote($c) . ' AS CHAR), CHAR(0))', $info['columns'])) . '))';
        }

        $db = $this->cluster->connection();
        $db->initialize();
        $db->connID->createFunction('md5', 'md5', 1);

        return 'md5(' . implode(" || char(31) || ", array_map(fn (string $c): string => 'COALESCE(CAST(' . $alias . $this->quote($c) . " AS TEXT), char(0))", $info['columns'])) . ')';
    }

    /**
     * A computed text, to be compared with the columns of cluster_rows. It has the
     * collation of the connection, which the server refuses to mix with another.
     */
    private function stored(string $expression): string
    {
        if (! $this->mysql()) {
            return $expression;
        }

        $this->rowsCollation ??= (array) $this->cluster->connection()->query(
            "SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'pk_value'",
            [$this->cluster->connection()->getPrefix() . 'cluster_rows'],
        )->getRowArray();

        return "CONVERT({$expression} USING {$this->rowsCollation['charset']}) COLLATE {$this->rowsCollation['collation']}";
    }

    /**
     * A table without a primary key: its rows are told apart by their content.
     * An entry says how many rows with a given content there must be.
     */
    private function counts(string $table, array $info, int $room): array
    {
        $db   = $this->cluster->connection();
        $rows = $this->quote($db->getPrefix() . 'cluster_rows');
        $real = $this->quote($db->getPrefix() . $table);
        $hash = $this->hash($info);
        $text = $this->mysql() ? 'CHAR' : 'TEXT';
        $list = [];
        $gone = $db->query("SELECT r.pk_value AS h, 0 AS n FROM {$rows} r WHERE r.tbl = ? AND NOT EXISTS (SELECT 1 FROM {$real} t WHERE " . $this->stored($hash) . " = r.pk_value) LIMIT {$room}", [$table])->getResultArray();
        $new  = count($gone) >= $room ? [] : $db->query(
            "SELECT c.h, c.n FROM (SELECT h, COUNT(*) AS n FROM (SELECT {$hash} AS h FROM {$real} t) x GROUP BY h) c LEFT JOIN {$rows} r ON r.tbl = ? AND r.pk_value = " . $this->stored('c.h')
            . " WHERE r.hash IS NULL OR r.hash <> " . $this->stored("CAST(c.n AS {$text})") . ' LIMIT ' . ($room - count($gone)),
            [$table],
        )->getResultArray();

        foreach ([...$gone, ...$new] as $found) {
            $row = (int) $found['n'] === 0 ? null : $db->query("SELECT t.* FROM {$real} t WHERE {$hash} = ? LIMIT 1", [$found['h']])->getRowArray();
            $db->table('cluster_rows')->where('tbl', $table)->where('pk_value', $found['h'])->delete();

            if ($row !== null) {
                $db->table('cluster_rows')->insert(['tbl' => $table, 'pk_value' => $found['h'], 'hash' => (string) $found['n']]);
            }

            $list[] = [
                'tbl' => $table, 'pk' => '', 'pk_value' => (string) $found['h'], 'op' => 'rows',
                'payload' => json_encode(['n' => $row === null ? 0 : (int) $found['n'], 'row' => $row === null ? null : $this->cluster->replication->encodeRow($row)], JSON_THROW_ON_ERROR),
            ];
        }

        return $list;
    }

    /**
     * The row without the columns the database computes itself. A value for one of
     * them is refused by MySQL, and every database computes the same from the rest.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function writable(string $table, array $row): array
    {
        static $generated = [];

        $db = $this->cluster->connection();

        if ($db->DBDriver !== 'MySQLi') {
            return $row;
        }

        $real = $db->getPrefix() . $table;
        $generated[$db->getDatabase()][$real] ??= array_column($db->query(
            'SELECT COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? '
            . "AND (EXTRA LIKE '%VIRTUAL%' OR EXTRA LIKE '%STORED%' OR EXTRA LIKE '%PERSISTENT%')",
            [$real],
        )->getResultArray(), 'c');

        return array_diff_key($row, array_flip($generated[$db->getDatabase()][$real]));
    }

    /**
     * On a replica: makes the number of rows with this content what the primary has.
     */
    public function setCount(string $table, string $hash, int $count, ?array $row): void
    {
        $info = $this->schema()['tables'][$table];
        $db   = $this->cluster->connection();
        $real = $this->quote($db->getPrefix() . $table);
        $same = $this->hash($info, '');
        $have = (int) $db->query("SELECT COUNT(*) AS n FROM {$real} WHERE {$same} = ?", [$hash])->getRowArray()['n'];

        if ($have === $count) {
            return;
        }

        $db->query("DELETE FROM {$real} WHERE {$same} = ?", [$hash]);

        for ($i = 0; $i < $count && $row !== null; $i++) {
            $db->table($table)->insert($this->writable($table, array_intersect_key($row, array_flip($info['fields']))));
        }
    }

    /**
     * Turns the noted structure changes into log entries: how to create the
     * table, or that it is gone.
     */
    private function define(array $noted, array $tables): int
    {
        $db          = $this->cluster->connection();
        $last        = (int) ($db->table('cluster_changes')->selectMax('id')->whereIn('op', ['s', 'a'])->get()->getRowArray()['id'] ?? 0);
        $definitions = $this->definitions();
        $entries     = [];

        // New columns only: the statements that add them
        foreach ($db->table('cluster_changes')->select('tbl, pk_value')->where('op', 'a')->where('id <=', $last)->get()->getResultArray() as $note) {
            $table = (string) $note['tbl'];

            if (! isset($tables[$table]) || in_array($table, $noted, true)) {
                continue;
            }

            $columns = [];
            $list    = (string) $note['pk_value']; // empty: only indexes changed

            foreach ($list === '' ? [] : explode(',', $list) as $column) {
                $columns[$column] = $this->columnSql($table, $column, $definitions[$table]['sql'][0] ?? '');
            }

            if (in_array(null, $columns, true)) {
                $noted[] = $table;
                $this->markAll($table);
            } else {
                $entries[] = ['tbl' => $table, 'pk' => '', 'pk_value' => '', 'op' => 'alter', 'payload' => json_encode(['shape' => $tables[$table]['shape'], 'columns' => $columns, 'indexes' => $tables[$table]['indexes']], JSON_THROW_ON_ERROR)];
            }
        }

        foreach (array_keys($tables) as $table) {
            if (in_array($table, $noted, true)) {
                $entries[] = ['tbl' => $table, 'pk' => '', 'pk_value' => '', 'op' => 'define', 'payload' => json_encode($definitions[$table], JSON_THROW_ON_ERROR)];
            }
        }

        foreach (array_diff($noted, array_keys($tables)) as $table) {
            $entries[] = ['tbl' => $table, 'pk' => '', 'pk_value' => '', 'op' => 'drop', 'payload' => null];
        }

        $this->log($entries);
        $db->table('cluster_changes')->whereIn('op', ['s', 'a'])->where('id <=', $last)->delete();

        return count($entries);
    }

    /** The statement that adds one column as the table has it, read from the table's definition */
    private function columnSql(string $table, string $column, string $create): ?string
    {
        $real = $this->quote($this->cluster->connection()->getPrefix() . $table);
        $name = preg_quote($column, '/');

        if ($this->mysql()) {
            return preg_match('/^\s*`' . $name . '`\s+(.*?),?\s*$/m', $create, $match) === 1 ? "ALTER TABLE {$real} ADD COLUMN " . $this->quote($column) . ' ' . $match[1] : null;
        }

        $body  = substr($create, (int) strpos($create, '(') + 1, (int) strrpos($create, ')') - (int) strpos($create, '(') - 1);
        $depth = 0;
        $item  = '';

        foreach ([...str_split($body), ','] as $char) {
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);

            if ($char === ',' && $depth === 0) {
                if (preg_match('/^\s*["`\[]?' . $name . '["`\]]?\s+(.*)$/s', $item, $match) === 1) {
                    return "ALTER TABLE {$real} ADD COLUMN " . $this->quote($column) . ' ' . trim($match[1]);
                }

                $item = '';

                continue;
            }

            $item .= $char;
        }

        return null;
    }

    /**
     * The indexes of a table that are not unique, each as the part of the
     * table's definition (SQLite: the statement) that makes it.
     *
     * @return array<string, string>
     */
    private function indexes(string $real): array
    {
        $db   = $this->cluster->connection();
        $list = [];

        if ($this->mysql()) {
            $row = $db->query('SHOW CREATE TABLE ' . $this->quote($real))->getRowArray();
            preg_match_all('/^\s*((?:FULLTEXT |SPATIAL )?KEY `((?:[^`]|``)+)`.*?),?\r?$/m', (string) ($row['Create Table'] ?? ''), $found, PREG_SET_ORDER);

            foreach ($found as $match) {
                $list[str_replace('``', '`', $match[2])] = $match[1];
            }
        } else {
            foreach ($db->query("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$real])->getResultArray() as $row) {
                if (stripos((string) $row['sql'], 'CREATE INDEX') === 0) {
                    $list[$row['name']] = $row['sql'];
                }
            }
        }

        ksort($list);

        return $list;
    }

    /** On a replica: the indexes that are not unique become those of the primary */
    private function reindex(string $table, array $wanted): void
    {
        $db   = $this->cluster->connection();
        $real = $db->getPrefix() . $table;
        $mine = $this->indexes($real);
        $drop = array_map(fn ($name): string => $this->quote((string) $name), array_keys(array_diff_assoc($mine, $wanted)));
        $make = array_values(array_diff_assoc($wanted, $mine));
        $form = $this->mysql() ? '/^(?:FULLTEXT |SPATIAL )?KEY `[^;]+$/' : '/^CREATE INDEX\b[^;]+$/i';

        if (preg_grep($form, $make) !== $make) {
            throw new ClusterException('Not the definition of an index.');
        }

        if ($drop === [] && $make === []) {
            return;
        }

        $db->disableForeignKeyChecks();

        try {
            if ($this->mysql()) {
                // One statement: an index a foreign key needs is replaced, never missing
                $parts = [...array_map(static fn (string $name): string => 'DROP INDEX ' . $name, $drop), ...array_map(static fn (string $sql): string => 'ADD ' . $sql, $make)];
                $db->query('ALTER TABLE ' . $this->quote($real) . ' ' . implode(', ', $parts));
            } else {
                foreach ($drop as $name) {
                    $db->query('DROP INDEX ' . $name);
                }

                foreach ($make as $sql) {
                    $db->query($sql);
                }
            }
        } finally {
            $db->enableForeignKeyChecks();
        }
    }

    /**
     * On a replica: a structure change from the log. Not inside a transaction;
     * doing it twice changes nothing.
     */
    public function restructure(array $entry): void
    {
        $table = (string) $entry['tbl'];

        if (preg_match('/^[A-Za-z0-9_$]{1,64}$/', $table) !== 1) {
            return;
        }

        if (in_array($table, $this->local(), true) || $this->cluster->excludes($table)) {
            $this->follow($entry);

            return;
        }

        if ($entry['op'] === 'alter') {
            $change = json_decode((string) $entry['payload'], true, 512, JSON_THROW_ON_ERROR);
            $mine   = $this->schema(true)['tables'][$table] ?? null;

            if ($mine !== null && $mine['shape'] !== $change['shape']) {
                foreach ($change['columns'] as $column => $sql) {
                    if (! in_array($column, $mine['fields'], true)) {
                        $this->cluster->connection()->query($this->translate($sql));
                    }
                }

                $this->install();
            }

            // A primary of an older version names no indexes
            if ($mine !== null && isset($change['indexes'])) {
                $this->reindex($table, $change['indexes']);
            }

            return;
        }

        $db = $this->cluster->connection();
        $db->disableForeignKeyChecks();

        try {
            // Also before "define": the table is made anew and its rows follow
            $db->query('DROP TABLE IF EXISTS ' . $this->quote($db->getPrefix() . $table));
        } finally {
            $db->enableForeignKeyChecks();
        }

        if ($entry['op'] === 'define') {
            $this->adopt([$table => json_decode((string) $entry['payload'], true, 512, JSON_THROW_ON_ERROR)], true);

            return;
        }

        $this->install();
    }

    /**
     * A table this node does not follow (natExcludeTables, natIncludeTables): the application still
     * expects it, with all its columns. What is in it stays; it is never dropped.
     */
    private function follow(array $entry): void
    {
        $table = (string) $entry['tbl'];

        if ($this->cluster->twoWay() !== [] || ! $this->cluster->excludes($table) || $entry['op'] === 'drop') {
            return;
        }

        $change = json_decode((string) $entry['payload'], true, 512, JSON_THROW_ON_ERROR);
        $db     = $this->cluster->connection();
        $db->resetDataCache();

        if ($entry['op'] === 'define') {
            $this->adopt([$table => $change]);
        } elseif ($db->tableExists($table, false)) {
            foreach (array_diff_key($change['columns'], array_flip($db->getFieldNames($table))) as $sql) {
                $db->query($this->translate($sql));
            }
        }
    }

    /**
     * "queries" mode: finds the rows of the noted tables that differ from
     * their fingerprints and logs them, in the same order as harvest().
     *
     * @return int entries logged (BATCH means there may be more)
     */
    private function compare(array $noted, array $tables): int
    {
        $db      = $this->cluster->connection();
        $rows    = $this->quote($db->getPrefix() . 'cluster_rows');
        $last    = (int) ($db->table('cluster_changes')->selectMax('id')->whereIn('op', ['t', 'k'])->get()->getRowArray()['id'] ?? 0);
        $exact   = $live = [];

        // Rows whose key is known are looked at alone, unless their table is compared anyway
        foreach ($db->table('cluster_changes')->select('tbl, pk_value')->where('op', 'k')->where('id <=', $last)->get()->getResultArray() as $note) {
            if (isset($tables[$note['tbl']]) && ! in_array($note['tbl'], $noted, true)) {
                $exact[$note['tbl']][(string) $note['pk_value']] = true;
            }
        }

        $names   = array_values(array_intersect(array_keys($tables), [...$noted, ...array_keys($exact)]));
        $text    = $this->mysql() ? 'CHAR' : 'TEXT';
        $entries = [];
        $room    = self::BATCH;

        foreach (array_reverse($names) as $table) {
            if ($room <= 0) {
                break;
            }

            $info = $tables[$table];

            if ($info['keys'] === []) {
                continue;
            }

            if (isset($exact[$table])) {
                $now          = $this->rows($table, $info['keys'], array_map(strval(...), array_keys($exact[$table])));
                $live[$table] = array_filter($now, static fn ($row): bool => $row !== null);
                $gone         = array_map(strval(...), array_keys(array_diff_key($now, $live[$table])));
            } else {
            $gone = array_column($db->query(
                "SELECT r.pk_value FROM {$rows} r WHERE r.tbl = ? AND NOT EXISTS (SELECT 1 FROM " . $this->quote($db->getPrefix() . $table)
                . ' t WHERE ' . $this->stored($this->key($info['keys'], 't')) . " = r.pk_value) LIMIT {$room}",
                [$table],
            )->getResultArray(), 'pk_value');
            }

            foreach (array_chunk($gone, 500) as $part) {
                $db->table('cluster_rows')->where('tbl', $table)->whereIn('pk_value', $part)->delete();
            }

            foreach ($gone as $value) {
                $entries[] = ['tbl' => $table, 'pk' => implode(',', $info['keys']), 'pk_value' => (string) $value, 'op' => 'delete', 'payload' => null];
            }

            $room -= count($gone);
        }

        foreach ($names as $table) {
            if ($room <= 0) {
                break;
            }

            $info = $tables[$table];

            if ($info['keys'] === []) {
                $found   = $this->counts($table, $info, $room);
                $entries = [...$entries, ...$found];
                $room -= count($found);

                continue;
            }

            $key  = 'CAST(' . $this->key($info['keys'], 't') . " AS {$text})";
            $hash = $this->hash($info);

            if (isset($exact[$table])) {
                if ($live[$table] === []) {
                    continue;
                }

                $keys = array_map(strval(...), array_keys($live[$table]));
                $old  = array_column($db->table('cluster_rows')->select('pk_value, hash')->where('tbl', $table)->whereIn('pk_value', $keys)->get()->getResultArray(), 'hash', 'pk_value');
                $new  = array_filter(
                    $db->query("SELECT {$key} AS k, {$hash} AS h FROM " . $this->quote($db->getPrefix() . $table) . ' t WHERE t.' . $this->quote($info['keys'][0]) . ' IN ?', [$keys])->getResultArray(),
                    static fn (array $row): bool => ($old[$row['k']] ?? '') !== $row['h'],
                );
            } else {
            $new  = $db->query(
                "SELECT {$key} AS k, {$hash} AS h FROM " . $this->quote($db->getPrefix() . $table) . " t LEFT JOIN {$rows} r ON r.tbl = ? AND r.pk_value = " . $this->stored($key)
                . " WHERE r.hash IS NULL OR r.hash <> " . $this->stored($hash) . " LIMIT {$room}",
                [$table],
            )->getResultArray();
            }

            $hashes = array_column($new, 'h', 'k');

            foreach (array_chunk(array_keys($hashes), 500) as $part) {
                $part = array_map(strval(...), $part);
                $db->table('cluster_rows')->where('tbl', $table)->whereIn('pk_value', $part)->delete();
                $db->table('cluster_rows')->insertBatch(array_map(static fn (string $k): array => ['tbl' => $table, 'pk_value' => $k, 'hash' => $hashes[$k]], $part));
            }

            foreach ($this->rows($table, $info['keys'], array_map(strval(...), array_keys($hashes))) as $value => $row) {
                if ($row !== null) {
                    $entries[] = [
                        'tbl' => $table, 'pk' => implode(',', $info['keys']), 'pk_value' => (string) $value, 'op' => 'upsert',
                        'payload' => json_encode($this->cluster->replication->encodeRow($row), JSON_THROW_ON_ERROR),
                    ];
                }
            }

            $room -= count($hashes);
        }

        $this->log($entries);

        if ($room <= 0) {
            return self::BATCH;
        }

        // Everything noted so far has been looked at
        $db->table('cluster_changes')->whereIn('op', ['t', 'k'])->where('id <=', $last)->delete();

        return count($entries);
    }

    /**
     * @param list<string> $values primary key values as text
     *
     * @return array<string, array|null> the rows as they are now, null for those that are gone
     */
    private function rows(string $table, array $keys, array $values): array
    {
        $db   = $this->cluster->connection();
        $rows = array_fill_keys($values, null);

        if (count($keys) > 1) {
            foreach ($values as $value) {
                $parts = explode(self::SEPARATOR, (string) $value);

                if (count($parts) === count($keys)) {
                    $rows[$value] = $db->table($table)->where(array_combine($keys, $parts))->get()->getRowArray();
                }
            }

            return $rows;
        }

        foreach (array_chunk($values, 500) as $part) {
            foreach ($db->table($table)->whereIn($keys[0], $part)->get()->getResultArray() as $row) {
                $rows[(string) $row[$keys[0]]] = $row;
            }
        }

        return $rows;
    }

    // ----------------------------------------------------------- structure

    /**
     * How to create every replicated table, parents first: what a replica
     * needs to have the same tables.
     *
     * @return array<string, array{shape: string, sql: list<string>}>
     */
    public function definitions(): array
    {
        $db   = $this->cluster->connection();
        $list = [];

        foreach ($this->schema()['tables'] as $table => $info) {
            $real = $db->getPrefix() . $table;

            if ($this->mysql()) {
                $row = $db->query('SHOW CREATE TABLE ' . $this->quote($real))->getRowArray();
                $sql = [preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? ''))];
            } else {
                $sql = array_column($db->query("SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('table', 'index') AND sql IS NOT NULL ORDER BY type DESC", [$real])->getResultArray(), 'sql');
            }

            $list[$table] = ['shape' => $info['shape'], 'sql' => $sql];
        }

        return $list;
    }

    /**
     * The statements that make a table of this database, also of one that is
     * not replicated here.
     *
     * @return list<string>
     */
    public function createStatements(string $table): array
    {
        $db   = $this->cluster->connection();
        $real = $db->getPrefix() . $table;

        if ($this->mysql()) {
            $row = $db->query('SHOW CREATE TABLE ' . $this->quote($real))->getRowArray();

            return [preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) ($row['Create Table'] ?? ''))];
        }

        return array_column($db->query("SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('table', 'index') AND sql IS NOT NULL ORDER BY type DESC", [$real])->getResultArray(), 'sql');
    }

    /** Makes a table from the statements of another node */
    public function makeTable(array $statements): void
    {
        foreach ($statements as $sql) {
            if (! is_string($sql) || preg_match('/^\s*CREATE\s+(TABLE|UNIQUE\s+INDEX|INDEX)\b/i', $sql) !== 1) {
                throw new ClusterException('Not the definition of a table.');
            }

            $this->cluster->connection()->query($this->translate($sql));
        }
    }

    /**
     * A statement of the primary, with the collations this server does not know
     * replaced by the closest one it has: the nodes may run different versions.
     */
    private function translate(string $sql): string
    {
        if (! $this->mysql()) {
            return $sql;
        }

        // Quoted text and names are skipped
        return (string) preg_replace_callback(
            '/(?:\'(?:[^\'\\\\]|\\\\.|\'\')*\'|`[^`]*`)(*SKIP)(*FAIL)|\bCOLLATE[ =]+\K\w+/is',
            fn (array $match): string => $this->collation($match[0]),
            $sql,
        );
    }

    private function collation(string $name): string
    {
        if (isset($this->collations[$name])) {
            return $this->collations[$name];
        }

        $charset = explode('_', $name)[0];
        // The same character set under its other name
        $alias = ['utf8' => 'utf8mb3', 'utf8mb3' => 'utf8'][$charset] ?? $charset;
        $exact = preg_match('/_(cs|bin)$/i', $name) === 1;
        $tries = [$name, $alias . substr($name, strlen($charset))];

        foreach ([$charset, $alias] as $set) {
            array_push($tries, ...($exact ? ["{$set}_bin"] : ["{$set}_unicode_520_ci", "{$set}_unicode_ci", "{$set}_general_ci"]));
        }

        foreach ($tries as $try) {
            // Newer MariaDB lists some collations without the character set in front
            $found = $this->cluster->connection()->query(
                'SELECT COUNT(*) AS n FROM information_schema.COLLATION_CHARACTER_SET_APPLICABILITY WHERE COLLATION_NAME = ? OR CONCAT(CHARACTER_SET_NAME, \'_\', COLLATION_NAME) = ?',
                [$try, $try],
            )->getRowArray();

            if ((int) $found['n'] > 0) {
                return $this->collations[$name] = $try;
            }
        }

        return $this->collations[$name] = $name;
    }

    /**
     * Makes the tables match the primary's definitions: creates those that
     * are missing and, with $replace, makes again (empty) those defined
     * differently. Not inside a transaction.
     *
     * Tables only this node has are left alone.
     *
     * @return bool every table of the primary is here, defined the same
     */
    public function adopt(array $definitions, bool $replace = false): bool
    {
        $db   = $this->cluster->connection();
        $mine = $this->schema(true)['tables'];
        $same = true;
        $work = [];

        foreach ($definitions as $table => $definition) {
            if (preg_match('/^[A-Za-z0-9_$]{1,64}$/', (string) $table) !== 1) {
                continue;
            }

            if (in_array($table, $this->local(), true) || $this->cluster->excludes((string) $table)) {
                // Not followed here, but the application expects it: made once, empty
                if ($this->cluster->twoWay() === [] && $this->cluster->excludes((string) $table) && ! $db->tableExists($table, false)) {
                    $work[$table] = $definition['sql'];
                }

                continue;
            }

            $exists = isset($mine[$table]) || $db->tableExists($table, false);

            if ($exists && ($mine[$table]['shape'] ?? '') === $definition['shape']) {
                continue;
            }

            if ($exists && ! $replace) {
                $same = false;

                continue;
            }

            $work[$table] = [...($exists ? ['DROP TABLE ' . $this->quote($db->getPrefix() . $table)] : []), ...$definition['sql']];
        }

        if ($work !== []) {
            $db->disableForeignKeyChecks();

            try {
                foreach ($work as $table => $statements) {
                    foreach ($statements as $sql) {
                        $db->query($this->translate($sql));
                    }

                    log_message('notice', 'cluster: table {table} was created as on the primary', ['table' => $table]);
                }
            } finally {
                $db->enableForeignKeyChecks();
            }

        }

        if ($work !== []) {
            $this->install();
        }

        return $same;
    }
}
