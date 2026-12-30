<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;

/** Primary: compare the data of all nodes */
class VerifyNodes extends ClusterJob
{
    public const NAME = 'cluster-verify';

    protected function handle(Cluster $cluster): bool
    {
        if ($cluster->isPrimary()) {
            $cluster->verifier->verify();
        }

        return false;
    }
}
