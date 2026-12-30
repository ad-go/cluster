<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CI4Cluster\Config\Cluster as ClusterConfig;
use CI4Cluster\Exceptions\NodeStoppedException;
use CI4Cluster\Exceptions\NotConnectedException;
use CI4Cluster\Exceptions\QuorumException;
use Throwable;

/**
 * Checks that the cluster can work on this hosting: what every node needs,
 * what must be the same on all of them, and one write followed from the
 * primary to every replica, through a table made for the test and dropped
 * after it.
 *
 * A check is [node, name, ok, detail]; ok is null for "works, but look at it".
 */
class Doctor
{
    private const TABLE = 'cluster_selftest';

    public function __construct(private readonly Cluster $cluster)
    {
    }

    /**
     * All checks, from any node.
     *
     * @return list<array{node: string, check: string, ok: bool|null, detail: string}>
     */
    public function run(): array
    {
        $me    = $this->cluster->nodeName();
        $rows  = $this->tag($me, $this->local());
        $facts = [$me => $this->facts()];
        $peers = array_column($this->cluster->peers(), null, 'name');

        // All at once: each looks at the others too, which takes seconds
        $replies = $this->cluster->replication->sendAll(array_map(static fn (array $peer): array => [$peer, 'cluster/check', []], $peers));

        foreach ($peers as $name => $peer) {
            try {
                $reply        = $replies[$name] instanceof Throwable ? throw $replies[$name] : $replies[$name];
                $rows         = [...$rows, ...$this->tag($name, $reply['checks'] ?? [])];
                $facts[$name] = $reply['facts'] ?? [];
            } catch (NodeStoppedException) {
                $rows[] = ['node' => $name, 'check' => 'reach', 'ok' => null, 'detail' => 'stopped'];
            } catch (NotConnectedException) {
                $rows[] = ['node' => $name, 'check' => 'reach', 'ok' => null, 'detail' => 'behind a NAT, not connected now'];
            } catch (Throwable $e) {
                $rows[] = ['node' => $name, 'check' => 'reach', 'ok' => false, 'detail' => $e->getMessage()];
            }
        }

        // What must not differ between the nodes
        foreach (['php', 'database', 'sqlMode', 'timeZone', 'hash', 'tables', 'capture'] as $fact) {
            // null: the node does not follow all the tables, so it has no value to compare
            $values = array_map(static fn (array $f): string => (string) ($f[$fact] ?? '?'), array_filter($facts, static fn (array $f): bool => ! array_key_exists($fact, $f) || $f[$fact] !== null));
            $rows[] = [
                'node' => '*', 'check' => 'same.' . $fact, 'ok' => count(array_unique($values)) === 1,
                'detail' => count(array_unique($values)) === 1 ? (string) reset($values) : implode(' / ', array_map(static fn (string $n, string $v): string => "{$n}: {$v}", array_keys($values), $values)),
            ];
        }

        $times  = array_map(static fn (array $f): int => (int) ($f['time'] ?? 0), $facts);
        $rows[] = ['node' => '*', 'check' => 'same.clock', 'ok' => max($times) - min($times) <= 10, 'detail' => (max($times) - min($times)) . ' s'];

        // One write, followed to every replica; made by the primary
        $state = $this->cluster->state();

        try {
            if ($state['role'] === 'primary') {
                $written = $this->write();
            } elseif (isset($peers[$state['primary_name']])) {
                $written = $this->cluster->replication->send($peers[$state['primary_name']], 'cluster/check', ['write' => true])['checks'] ?? [];
            } else {
                $written = [['check' => 'write', 'ok' => false, 'detail' => 'no primary']];
            }
        } catch (Throwable $e) {
            $written = [['check' => 'write', 'ok' => false, 'detail' => $e->getMessage()]];
        }

        return [...$rows, ...$this->tag('*', $written)];
    }

    /** What another node asks of this one */
    public function serve(array $data): array
    {
        if (isset($data['probe'])) {
            $db = $this->cluster->connection();
            $db->resetDataCache();
            $exists = $db->tableExists(self::TABLE);

            return ['table' => $exists, 'found' => $exists && $db->table(self::TABLE)->where('v', (string) $data['probe'])->countAllResults() === 1];
        }

        if (! empty($data['write'])) {
            return ['checks' => $this->write()];
        }

        return ['checks' => $this->local(), 'facts' => $this->facts()];
    }

    /** @return list<array{check: string, ok: bool|null, detail: string}> */
    public function local(): array
    {
        $db     = $this->cluster->connection();
        $mysql  = $db->DBDriver === 'MySQLi';
        $checks = [];
        $add    = static function (string $check, ?bool $ok, string $detail = '') use (&$checks): void {
            $checks[] = ['check' => $check, 'ok' => $ok, 'detail' => $detail];
        };
        $try = static function (string $check, callable $work) use ($add): void {
            try {
                [$ok, $detail] = $work();
                $add($check, $ok, $detail);
            } catch (Throwable $e) {
                $add($check, false, $e->getMessage());
            }
        };

        $add('php', PHP_VERSION_ID >= 80200, PHP_VERSION);
        $missing = array_filter(['curl', 'mbstring', 'json', $mysql ? 'mysqli' : 'sqlite3'], static fn (string $e): bool => ! extension_loaded($e));
        $add('extensions', $missing === [], $missing === [] ? '' : 'missing: ' . implode(', ', $missing));
        $try('database', fn (): array => [true, $this->facts()['database']]);
        $try('state', function (): array {
            $state = $this->cluster->state();

            return [$this->cluster->healthy() ? true : null, "{$state['role']}, {$state['sync']}" . ($this->cluster->config->stopped ? ', stopped' : '')];
        });
        $try('lock', fn (): array => [$this->cluster->transaction(static fn (): bool => true), '']);
        $try('engine', function () use ($db, $mysql): array {
            if (! $mysql) {
                return [true, ''];
            }

            $wrong = array_column($db->query("SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE <> 'InnoDB'")->getResultArray(), 'name');
            $wrong = array_values(array_intersect($wrong, array_map($db->prefixTable(...), $this->cluster->tables())));

            return [$wrong === [], $wrong === [] ? '' : 'not InnoDB: ' . implode(', ', $wrong)];
        });
        $try('capture', function (): array {
            $schema = $this->cluster->capture->schema(true);

            if ($schema['mode'] === 'queries') {
                return [null, 'queries'];
            }

            $have = $this->cluster->capture->triggerCount();
            $want = 3 * count($schema['tables']);

            return [$have === $want, "triggers: {$have}/{$want}"];
        });
        $try('writable', static function (): array {
            $bad = array_filter([WRITEPATH, ROOTPATH . '.env'], static fn (string $p): bool => ! is_writable($p));

            return [$bad === [], $bad === [] ? '' : 'not writable: ' . implode(', ', array_map(basename(...), $bad))];
        });
        $try('tick', function (): array {
            $last = $this->cluster->state()['tick_at'];
            $ago  = time() - $last;

            return [$last > 0 && $ago <= 180 ? true : null, $last > 0 ? "{$ago} s" : 'never'];
        });

        // A name that does not exist is most likely a mistake
        if (($excluded = [...$this->cluster->excludedTables(), ...$this->cluster->excludedFolders()]) !== []) {
            $db->resetDataCache();
            $unknown = array_filter(array_map(static fn (string $table): string => ltrim($table, '+'), $this->cluster->tableRule()), static fn (string $table): bool => $table !== '' && ! $db->tableExists($table, false));
            $add('excluded', $unknown === [] ? true : null, str_replace(['!code', '+'], ['only writable', 'only '], implode(', ', $excluded)) . ($unknown === [] ? '' : '; no such table: ' . implode(', ', $unknown)));
        }

        // Those behind a NAT come to the nodes that can be reached
        foreach ($this->cluster->isNat() ? [] : array_keys($this->cluster->nodes(), ClusterConfig::NAT, true) as $name) {
            $here = $this->cluster->connector->mailbox()->connected($name);
            $add('nat.' . $name, $here ? true : null, $here ? '' : 'not connected');
        }

        foreach ($this->cluster->voters() as $peer) {
            $start = microtime(true);
            $curl  = curl_init($peer['url'] . 'cluster/health');
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5]);
            curl_exec($curl);
            $code  = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            curl_close($curl);
            $add('http.' . $peer['name'], in_array($code, [200, 503], true), ($code > 0 ? "HTTP {$code}" : $error) . ', ' . (int) round((microtime(true) - $start) * 1000) . ' ms');
        }

        return $checks;
    }

    /** What is compared between the nodes */
    private function facts(): array
    {
        $db    = $this->cluster->connection();
        $mysql = $db->DBDriver === 'MySQLi';
        $one   = static fn (string $sql): string => (string) (array_values($db->query($sql)->getRowArray() ?? [''])[0] ?? '');

        try {
            $schema = $this->cluster->capture->schema(true);
        } catch (Throwable) {
            $schema = ['fingerprint' => '?', 'mode' => '?'];
        }

        return [
            'php'      => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'database' => $mysql ? $one('SELECT VERSION()') : $db->getVersion(),
            'sqlMode'  => $mysql ? $one('SELECT @@SESSION.sql_mode') : '',
            'timeZone' => ($mysql ? $one('SELECT @@SESSION.time_zone') . ', ' : '') . date_default_timezone_get(),
            // The fingerprint of a row must come out the same on every node
            'hash'     => $mysql
                ? $one("SELECT MD5(CONCAT_WS(CHAR(31), CAST(42 AS CHAR), CAST(1.50 AS CHAR), CAST(0.1E0 AS CHAR), CAST(CAST('2026-01-02 03:04:05' AS DATETIME) AS CHAR), COALESCE(CAST(NULL AS CHAR), CHAR(0)), 'șț'))")
                : md5('42|1.50|0.1|2026-01-02 03:04:05|șț'),
            'tables'   => $this->cluster->excludedTables() === [] ? substr((string) $schema['fingerprint'], 0, 12) : null,
            'capture'  => (string) $schema['mode'],
            'time'     => time(),
        ];
    }

    /**
     * On the primary: creates a table, writes a row, and asks every replica
     * whether it has the table and the row; then drops the table and asks again.
     */
    private function write(): array
    {
        $db     = $this->cluster->connection();
        $real   = $db->prefixTable(self::TABLE);
        $token  = bin2hex(random_bytes(8));
        $checks = [];
        $ask    = function (string $want) use ($token): array {
            $this->cluster->beat();
            $missing = [];
            $peers   = $this->cluster->peers();
            $replies = $this->cluster->replication->sendAll(array_map(static fn (array $peer): array => [$peer, 'cluster/check', ['probe' => $token]], $peers));

            foreach ($peers as $i => $peer) {
                try {
                    $reply = $replies[$i] instanceof Throwable ? throw $replies[$i] : $replies[$i];

                    if (($want === 'row') !== (bool) ($want === 'row' ? $reply['found'] : $reply['table'])) {
                        $missing[] = $peer['name'];
                    }
                } catch (NodeStoppedException|NotConnectedException) {
                    // gets it when it is started
                } catch (Throwable) {
                    $missing[] = $peer['name'] . ' (unreachable)';
                }
            }

            return [$missing === [], $missing === [] ? '' : ($want === 'row' ? 'missing on: ' : 'still on: ') . implode(', ', $missing)];
        };
        $send = function (): ?bool {
            $this->cluster->capture->refresh();

            try {
                $this->cluster->flush(10.0);

                return true;
            } catch (QuorumException) {
                return null;
            }
        };

        try {
            $db->query("DROP TABLE IF EXISTS {$real}");
            $db->query("CREATE TABLE {$real} (id INT NOT NULL PRIMARY KEY, v VARCHAR(40))");
            $this->cluster->capture->refresh();
            $db->table(self::TABLE)->insert(['id' => 1, 'v' => $token]);
            $checks[] = ['check' => 'write.confirmed', 'ok' => $send(), 'detail' => ''];
            [$ok, $detail] = $ask('row');
            $checks[] = ['check' => 'write.replicated', 'ok' => $ok, 'detail' => $detail];
        } finally {
            $db->query("DROP TABLE IF EXISTS {$real}");
            $send();
        }

        [$ok, $detail] = $ask('gone');
        $checks[] = ['check' => 'write.dropped', 'ok' => $ok, 'detail' => $detail];

        return $checks;
    }

    private function tag(string $node, array $checks): array
    {
        return array_map(static fn (array $c): array => ['node' => $node, 'check' => (string) $c['check'], 'ok' => $c['ok'] ?? null, 'detail' => (string) ($c['detail'] ?? '')], $checks);
    }

    /**
     * For people: one line per check.
     *
     * @return list<string>
     */
    public function report(): array
    {
        return array_map(static function (array $c): string {
            $label = lang('Cluster.check.' . preg_replace('/^(http|nat)\..*$/', '$1', $c['check']));

            return ($c['ok'] === true ? 'ok  ' : ($c['ok'] === false ? 'FAIL' : 'warn')) . " {$c['node']}: {$label}" . (preg_match('/^(?:http|nat)\.(.+)$/', $c['check'], $m) === 1 ? ' ' . $m[1] : '')
                . ($c['detail'] === '' ? '' : " - {$c['detail']}");
        }, $this->run());
    }
}
