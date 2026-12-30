<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;

/** Primary: log rows that existed before the cluster */
class SeedLog extends ClusterJob
{
    public const NAME = 'cluster-seed';

    protected bool $untilDone = true;

    protected function handle(Cluster $cluster): bool
    {
        $cluster->seed($this->data['tables'] ?? null);
        $cluster->queue(Sync::NAME, once: true);

        return false;
    }
}
