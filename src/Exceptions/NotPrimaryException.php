<?php

declare(strict_types=1);

namespace CI4Cluster\Exceptions;

/**
 * A write was attempted on a node that is not the primary.
 */
class NotPrimaryException extends ClusterException
{
    public function __construct(public readonly string $primaryName)
    {
        parent::__construct('This node is not the primary. Writes go to: ' . ($primaryName ?: 'unknown'));
    }
}
