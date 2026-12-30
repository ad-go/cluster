<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;

/** Replica: take a fresh copy from the primary */
class ResyncNode extends ClusterJob
{
    public const NAME = 'cluster-resync';

    protected bool $untilDone = true;

    protected function handle(Cluster $cluster): bool
    {
        // Asked for automatically: nothing to do if the log caught up meanwhile
        $state  = $cluster->state();
        $needed = $state['role'] === 'replica' && in_array($state['sync'], ['copy', 'loading'], true);

        return (empty($this->data['auto']) || $needed) && $cluster->snapshot->resync();
    }
}
