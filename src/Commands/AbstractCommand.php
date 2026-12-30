<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Throwable;

abstract class AbstractCommand extends BaseCommand
{
    protected $group = 'Cluster';

    public function run(array $params)
    {
        try {
            return $this->handle($params);
        } catch (Throwable $e) {
            CLI::error($e->getMessage());

            return EXIT_ERROR;
        }
    }

    abstract protected function handle(array $params): int;

}
