<?php

declare(strict_types=1);

namespace CI4Cluster\Exceptions;

use CodeIgniter\Exceptions\HTTPExceptionInterface;

class QuorumException extends ClusterException implements HTTPExceptionInterface
{
    /**
     * @param bool $saved the data is stored on this node, but not confirmed
     */
    public function __construct(string $message, public readonly bool $saved)
    {
        parent::__construct($message, 503); // the code is the HTTP status
    }
}
