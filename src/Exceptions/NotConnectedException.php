<?php

declare(strict_types=1);

namespace CI4Cluster\Exceptions;

/** The node is behind a NAT and has no connection open to this one now */
class NotConnectedException extends ClusterException
{
}
