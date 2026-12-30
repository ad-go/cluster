<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;

/**
 * Every cycle of a node behind a NAT with two-way tables: what changed on each
 * side goes to the other.
 */
class SyncTwoWay extends ClusterJob
{
    public const NAME = 'cluster-twoway';

    protected function handle(Cluster $cluster): bool
    {
        return $cluster->twoWaySync->sync(! empty($this->data['force']))['more'];
    }
}
