<?php

declare(strict_types=1);

use CI4Cluster\Cluster;

if (! function_exists('cluster')) {
    function cluster(): Cluster
    {
        return service('cluster');
    }
}
