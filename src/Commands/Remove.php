<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

class Remove extends AbstractCommand
{
    protected $name        = 'cluster:remove';
    protected $description = 'On the primary: takes a node out of the cluster';
    protected $usage       = 'cluster:remove <node>';

    protected function handle(array $params): int
    {
        $missed = service('cluster')->removeNode((string) ($params[0] ?? ''));

        CLI::write(lang('Cluster.removed'), 'green');

        foreach ($missed as $name) {
            CLI::error(lang('Cluster.notTold', [$name]));
        }

        return $missed === [] ? EXIT_SUCCESS : EXIT_ERROR;
    }
}
