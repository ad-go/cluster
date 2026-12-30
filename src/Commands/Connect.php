<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

/**
 * The tick of a node behind a NAT, from the command line: the periodic work,
 * then the connections to the other nodes for about a minute.
 */
class Connect extends AbstractCommand
{
    protected $name        = 'cluster:connect';
    protected $description = 'On a node behind a NAT: does the periodic work and keeps the connections for about a minute';
    protected $usage       = 'cluster:connect';

    protected function handle(array $params): int
    {
        $cluster = service('cluster');

        if (! $cluster->isNat()) {
            CLI::error('Only for a node behind a NAT ("name=nat" in cluster.nodes).');

            return EXIT_ERROR;
        }

        $cluster->tick([]);
        $cluster->connector->run();

        return EXIT_SUCCESS;
    }
}
