<?php

declare(strict_types=1);

namespace CI4Cluster\Exceptions;

/** The log no longer goes back far enough: the replica needs a full copy */
class SnapshotNeededException extends ClusterException
{
}
