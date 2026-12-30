<?php

declare(strict_types=1);

namespace CI4Cluster\Config;

use CI4Cluster\Authentication\NodeAuthenticator;
use CI4Cluster\Filters\ControlAuth;
use CI4Cluster\Filters\Gateway;
use CI4Cluster\Filters\NodeAuth;
use CI4Cluster\Filters\TickAuth;
use CI4Cluster\Jobs\ResyncNode;
use CI4Cluster\Jobs\SeedLog;
use CI4Cluster\Jobs\Sync;
use CI4Cluster\Jobs\SyncFiles;
use CI4Cluster\Jobs\SyncTwoWay;
use CI4Cluster\Jobs\VerifyNodes;

/**
 * Plugs the package into CodeIgniter, Shield, Queue and Settings.
 */
class Registrar
{
    public static function Filters(): array
    {
        return ['aliases' => ['clusterGateway' => Gateway::class, 'clusterNode' => NodeAuth::class, 'clusterTick' => TickAuth::class, 'clusterControl' => ControlAuth::class]];
    }

    public static function Auth(): array
    {
        return ['authenticators' => ['cluster' => NodeAuthenticator::class]];
    }

    public static function Queue(): array
    {
        $jobs = [Sync::class, ResyncNode::class, SeedLog::class, VerifyNodes::class, SyncFiles::class, SyncTwoWay::class];

        return ['jobHandlers' => array_combine(array_map(static fn (string $job): string => $job::NAME, $jobs), $jobs)];
    }
}
