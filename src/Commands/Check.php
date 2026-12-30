<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

class Check extends AbstractCommand
{
    protected $name        = 'cluster:check';
    protected $description = 'Checks every node and follows a test write from the primary to the replicas';
    protected $usage       = 'cluster:check';

    protected function handle(array $params): int
    {
        $lines = service('cluster')->doctor->report();

        foreach ($lines as $line) {
            CLI::write($line, str_starts_with($line, 'FAIL') ? 'red' : (str_starts_with($line, 'warn') ? 'yellow' : 'green'));
        }

        return preg_grep('/^FAIL/', $lines) === [] ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
