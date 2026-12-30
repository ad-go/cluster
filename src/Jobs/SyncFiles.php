<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;

/**
 * Files, every cycle: the primary hashes what is new, a replica takes what
 * differs. With "force" also the removals held back for being too many.
 */
class SyncFiles extends ClusterJob
{
    public const NAME = 'cluster-files';

    protected function handle(Cluster $cluster): bool
    {
        if (! $cluster->files->enabled()) {
            return false;
        }

        return match ($cluster->state()['role']) {
            'primary' => $cluster->files->index(),
            'replica' => $cluster->files->pull(! empty($this->data['force'])),
            default   => false,
        };
    }
}
