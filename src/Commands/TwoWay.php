<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

/**
 * One full round of the two-way tables, now, with what it did.
 */
class TwoWay extends AbstractCommand
{
    protected $name        = 'cluster:twoway';
    protected $description = 'On a node behind a NAT: synchronises the two-way tables now';
    protected $usage       = 'cluster:twoway [--force]';
    protected $options     = ['--force' => 'Also the removals held back for being too many'];

    protected function handle(array $params): int
    {
        $cluster = service('cluster');

        if ($cluster->twoWay() === [] && $cluster->sharedFolders() === []) {
            CLI::error('Nothing goes both ways: cluster.twoWayTables or cluster.twoWayFiles, on a node behind a NAT.');

            return EXIT_ERROR;
        }

        $force = array_key_exists('force', $params) || CLI::getOption('force') !== null;

        do {
            $report = $cluster->twoWaySync->sync($force, true);

            foreach ($report['tables'] as $table => $done) {
                CLI::write($table . ': ' . implode(' ', array_map(static fn (string $k, $v): string => "{$k}={$v}", array_keys($done), $done)));
            }
        } while ($report['more']);

        do {
            $files = $cluster->files->share($force, true);

            if ($files['report'] !== []) {
                CLI::write('files: ' . implode(' ', array_map(static fn (string $k, $v): string => "{$k}={$v}", array_keys($files['report']), $files['report'])));
            }
        } while ($files['more'] && ! isset($files['report']['error']));

        if (! $cluster->config->twoWayWrite) {
            CLI::write('cluster.twoWayWrite is off: nothing was written in this database ("would" = what it would write).');
        }

        return array_filter(array_column($report['tables'], 'error')) === [] && ! isset($files['report']['error']) ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
