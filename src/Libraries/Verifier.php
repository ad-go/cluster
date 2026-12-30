<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use Throwable;

/**
 * Compares the data itself: finds what the log cannot show, such as a row
 * changed directly in one database. Nodes that differ from the majority are
 * marked broken and stop serving their data; repairing them is a resync.
 */
class Verifier
{
    public function __construct(private readonly Cluster $cluster)
    {
    }

    /**
     * Checksum of every replicated table at the current log position.
     *
     * @return array{head: int, tables: array<string, string>}
     */
    public function digest(?array $only = null): array
    {
        // The lock keeps writes out while reading
        return $this->cluster->transaction(function () use ($only): array {
            $tables   = [];
            $volatile = array_flip($this->cluster->config->volatileColumns);

            foreach (array_intersect($only ?? $this->cluster->tables(), $this->cluster->tables()) as $table) {
                $query = $this->cluster->connection()->table($table)->get();
                $sum   = str_repeat("\0", 32);
                $count = 0;

                while ($row = $query->getUnbufferedRow('array')) {
                    $row = array_diff_key($row, $volatile);
                    ksort($row);
                    $row = array_map(static fn ($v) => $v === null ? null : (string) $v, $row);
                    // XOR of the row hashes does not depend on the order
                    $sum ^= hash('sha256', serialize($row), true);
                    $count++;
                }

                $tables[$table] = $count . ':' . bin2hex($sum);
            }

            return ['head' => $this->cluster->state()['head'], 'tables' => $tables];
        });
    }

    /**
     * Primary side. Returns one line per node.
     *
     * @return list<string>
     */
    public function verify(): array
    {
        if (! $this->cluster->isPrimary()) {
            return ['Run on the primary.'];
        }

        $same = $different = $lines = $skipped = [];
        $peers = $this->cluster->peers();

        // One table at a time: writes wait only while that table is read here and on the replicas
        foreach ($this->cluster->tables() as $table) {
            $this->cluster->flush($this->cluster->config->jobBudget, false);
            $this->cluster->beat();

            $replies = $this->cluster->transaction(function () use ($table, $peers): array {
                $mine    = $this->digest([$table]);
                $replies = ['' => $mine['tables'][$table] ?? ''];

                foreach ($peers as $peer) {
                    try {
                        $reply                   = $this->cluster->replication->send($peer, 'cluster/digest', ['head' => $mine['head'], 'tables' => [$table]]);
                        $replies[$peer['name']] = match (true) {
                            ($reply['status'] ?? '') !== 'ok'                                   => null,
                            in_array($table, (array) ($reply['excluded'] ?? []), true) => $replies[''], // it does not follow this one
                            default                                                    => (string) ($reply['digest'][$table] ?? ''),
                        };
                    } catch (Throwable) {
                        $replies[$peer['name']] = null;
                    }
                }

                return $replies;
            });

            foreach ($peers as $peer) {
                $name = $peer['name'];

                if ($replies[$name] === null) {
                    $skipped[$name] = true;
                } elseif ($replies[$name] !== $replies['']) {
                    $different[$name][$table] = $replies[$name];
                }
            }
        }

        foreach ($peers as $peer) {
            $name = $peer['name'];

            if (isset($different[$name])) {
                $lines[] = "{$name}: DIFFERENT (" . implode(', ', array_keys($different[$name])) . ')';
            } elseif (isset($skipped[$name])) {
                $lines[] = "{$name}: skipped (unreachable or behind)";
            } else {
                $same[]  = $name;
                $lines[] = "{$name}: same";
            }
        }

        if ($different === []) {
            return $lines;
        }

        if (count($same) + 1 > count($different)) {
            foreach (array_keys($different) as $name) {
                $this->cluster->replication->evict($this->cluster->peer($name));
                $this->cluster->updatePeer($name, ['last_error' => 'diverged: data differs from the majority']);
                $lines[] = "{$name}: taken out of service, resync it";
            }
        } elseif (count($different) > 1 && count(array_unique(array_map(serialize(...), $different))) === 1) {
            $lines[] = 'This primary differs from the majority. Nothing was changed: compare the data and promote a replica.';
        } else {
            $lines[] = 'No majority to decide which copy is right. Nothing was changed.';
        }

        log_message('critical', 'cluster: data differs between nodes: {report}', ['report' => implode('; ', $lines)]);

        return $lines;
    }
}
