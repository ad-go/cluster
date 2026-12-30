<?php
// php dump.php <node.db> [full]: fingerprint of all replicated tables (volatile columns left out)
$db = new SQLite3($argv[1]);
$db->busyTimeout(5000);
$out   = '';
$local = ['cluster_state', 'cluster_mode', 'cluster_log', 'cluster_peers', 'cluster_changes', 'cluster_rows', 'queue_jobs', 'queue_jobs_failed', 'migrations', 'auth_logins', 'auth_token_logins', 'node_notes'];
$list  = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");

while ($table = $list->fetchArray(SQLITE3_NUM)) {
    if (in_array($table[0], $local, true)) {
        continue;
    }

    $keys = [];
    $info = $db->query("PRAGMA table_info(\"{$table[0]}\")");

    while ($column = $info->fetchArray(SQLITE3_ASSOC)) {
        if ($column['pk'] > 0) {
            $keys[$column['pk']] = '"' . $column['name'] . '"';
        }
    }

    ksort($keys);
    $rows = $db->query("SELECT * FROM \"{$table[0]}\" ORDER BY " . ($keys === [] ? '1, 2' : implode(', ', $keys)));

    while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
        unset($row['last_active'], $row['last_used_at'], $row['updated_at']);
        $out .= $table[0] . json_encode($row) . "\n";
    }
}

echo ($argv[2] ?? '') === 'full' ? $out : md5($out), "\n";
