<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

class Install extends AbstractCommand
{
    protected $name        = 'cluster:install';
    protected $description = 'Migrates, configures peers and sets the role';
    protected $usage       = 'cluster:install';

    protected function handle(array $params): int
    {
        foreach ((new \CI4Cluster\Libraries\Installer(service('cluster')))->install() as $line) {
            CLI::write($line);
        }

        return EXIT_SUCCESS;
    }
}
