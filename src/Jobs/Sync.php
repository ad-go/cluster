<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;

/**
 * The work of every cycle. The primary sends heartbeats and missing entries;
 * a replica checks that the primary is alive and elects another if not.
 */
class Sync extends ClusterJob
{
    public const NAME = 'cluster-sync';

    protected function handle(Cluster $cluster): bool
    {
        $state = $cluster->state();

        // Changes made outside web requests (commands, other tools), and what a seed left to do
        $more = $state['role'] === 'primary' && $cluster->flush($cluster->config->jobBudget, false);

        match ($state['role']) {
            'primary' => $cluster->beat(),
            'replica' => $cluster->election->watch(),
            default   => null, // not installed
        };

        // A replica that needs a copy keeps asking until it has one
        if ($state['role'] === 'replica' && in_array($state['sync'], ['copy', 'loading'], true)) {
            $cluster->ensureResync();
        }

        $cluster->replication->prune();

        return $more;
    }
}
