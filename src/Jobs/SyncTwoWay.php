<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;

/**
 * Every cycle of a node behind a NAT with two-way tables or folders: what
 * changed on each side goes to the other.
 */
class SyncTwoWay extends ClusterJob
{
    public const NAME = 'cluster-twoway';

    protected function handle(Cluster $cluster): bool
    {
        $force  = ! empty($this->data['force']);
        $tables = $cluster->twoWaySync->sync($force)['more'];
        $files  = $cluster->files->share($force)['more'];

        return $tables || $files;
    }
}
