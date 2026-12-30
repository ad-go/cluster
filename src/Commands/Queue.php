<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

class Queue extends AbstractCommand
{
    private const JOBS = ['sync', 'seed', 'resync', 'verify', 'files'];

    protected $name        = 'cluster:queue';
    protected $description = 'Queues a cluster job: sync, seed (primary), resync (replica), verify (primary) or files';
    protected $usage       = 'cluster:queue <sync|seed|resync|verify|files> [--force]';

    protected function handle(array $params): int
    {
        $job = (string) ($params[0] ?? '');

        if (! in_array($job, self::JOBS, true)) {
            CLI::error($this->usage);

            return EXIT_ERROR;
        }

        // --force: for files, also the removals held back for being too many
        $force = array_key_exists('force', $params) || CLI::getOption('force') !== null;
        service('cluster')->queue('cluster-' . $job, $job === 'files' && $force ? ['force' => true] : []);
        CLI::write(lang('Cluster.queued'));

        return EXIT_SUCCESS;
    }
}
