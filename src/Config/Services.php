<?php

declare(strict_types=1);

namespace CI4Cluster\Config;

use CI4Cluster\Cluster as ClusterLibrary;
use CodeIgniter\Config\BaseService;

class Services extends BaseService
{
    public static function cluster(bool $getShared = true): ClusterLibrary
    {
        if ($getShared) {
            return static::getSharedInstance('cluster');
        }

        /** @var Cluster $config */
        $config = config('Cluster');

        return new ClusterLibrary($config, db_connect($config->dbGroup === '' ? null : $config->dbGroup));
    }
}
