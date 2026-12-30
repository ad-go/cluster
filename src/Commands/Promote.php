<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

class Promote extends AbstractCommand
{
    protected $name        = 'cluster:promote';
    protected $description = 'Makes this replica the primary (--force may lose data)';
    protected $usage       = 'cluster:promote [--force]';

    protected function handle(array $params): int
    {
        $problems = service('cluster')->election->promote(array_key_exists('force', $params) || CLI::getOption('force') !== null);

        foreach ($problems as $problem) {
            CLI::error($problem);
        }

        if ($problems !== []) {
            return EXIT_ERROR;
        }

        CLI::write(lang('Cluster.promoted'), 'green');

        return EXIT_SUCCESS;
    }
}
