<?php

declare(strict_types=1);

namespace CI4Cluster\Exceptions;

/** The node answered that it was stopped by the administrator (Config\Cluster::$stopped) */
class NodeStoppedException extends ClusterException
{
}
