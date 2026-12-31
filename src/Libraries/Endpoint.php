<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Authentication\NodeAuthenticator;
use CI4Cluster\Cluster;
use CI4Cluster\Exceptions\ClusterException;

/**
 * What a node answers to another node. The request came over HTTP
 * (NodeController) or, behind a NAT, through an open connection (Connector).
 */
class Endpoint
{
    public const ACTIONS = ['apply', 'status', 'vote', 'beat', 'snapshot', 'digest', 'files', 'check', 'wait', 'twoway'];

    public function __construct(private readonly Cluster $cluster)
    {
    }

    /**
     * The signed body must come from the node it names, be addressed to this
     * node and be recent.
     *
     * @param string $body as sent: the signature was checked on it
     * @param string $from the node that signed it
     *
     * @return array{0: int, 1: array} HTTP status, answer
     */
    public function answer(string $action, string $body, string $encoding, string $from): array
    {
        if ($encoding === 'gzip') {
            $body = (string) @gzdecode($body);
        }

        $data = json_decode($body, true);

        if (! is_array($data)
            || $from === ''
            || ($data['from'] ?? '') !== $from
            || ($data['to'] ?? '') !== $this->cluster->nodeName()
            || abs(time() - (int) ($data['ts'] ?? 0)) > $this->cluster->config->clockSkew) {
            return [403, ['status' => 'refused']];
        }

        // Stopped: as if it were down, except that it may be taken out of the cluster
        if ($this->cluster->config->stopped && empty($data['remove'])) {
            return [503, ['status' => 'stopped']];
        }

        return [200, match ($action) {
            'apply'    => $this->cluster->replication->receive($data),
            'status'   => $this->cluster->state(),
            'vote'     => $this->cluster->election->vote($data),
            'beat'     => $this->beat($data),
            'snapshot' => $this->snapshot($data),
            'digest'   => $this->digest($data),
            'files'    => $this->cluster->files->serve($data), // what a replica asks about the files of the primary
            'check'    => $this->cluster->doctor->serve($data), // while the cluster is being checked
            'twoway'   => $this->cluster->twoWaySync->serve($data), // tables a node behind a NAT writes too
            'wait'     => $this->cluster->connector->hold($data),
            default    => throw new ClusterException("Unknown request: {$action}"),
        }];
    }

    /** The answer to a request that carries its signature in $headers ("Name: value") */
    public function signed(string $action, string $body, array $headers): array
    {
        $values = [];

        foreach ($headers as $header) {
            [$name, $value]                = explode(':', (string) $header, 2) + [1 => ''];
            $values[strtolower(trim($name))] = trim($value);
        }

        $result = auth('cluster')->getAuthenticator()->attempt(['token' => $values[strtolower(NodeAuthenticator::HEADER)] ?? '', 'body' => $body]);

        return $result->isOK()
            ? $this->answer($action, $body, $values[strtolower(NodeAuthenticator::ENCODING)] ?? '', (string) $result->extraInfo()->username)
            : [401, ['status' => 'unauthorized']];
    }

    private function snapshot(array $data): array
    {
        try {
            return $this->cluster->snapshot->chunk($data);
        } catch (ClusterException $e) {
            return ['status' => $e->getMessage()];
        }
    }

    private function digest(array $data): array
    {
        $asked  = isset($data['tables']) ? (array) $data['tables'] : null;
        $digest = $this->cluster->verifier->digest($asked);
        // Also those this node does not have at all, when it would not follow them
        $excluded = [...$this->cluster->excludedTables(), ...array_filter($asked ?? [], fn ($table): bool => $this->cluster->excludes((string) $table))];

        return $digest['head'] === (int) $data['head']
            ? ['status' => 'ok', 'digest' => $digest['tables'], 'excluded' => array_values(array_unique($excluded))]
            : ['status' => 'behind'];
    }

    /**
     * A replica asks for a heartbeat; with rewind it has just changed position.
     */
    private function beat(array $data): array
    {
        $cluster = $this->cluster;

        // The primary takes a node out of the cluster
        if (! empty($data['remove'])) {
            if ($data['from'] !== $cluster->state()['primary_name']) {
                return ['removed' => false];
            }

            $cluster->forgetNode((string) $data['remove']);

            return ['removed' => true];
        }

        // The primary gives its role to this node
        if (! empty($data['takeover'])) {
            return ['promoted' => $data['from'] === $cluster->state()['primary_name'] && $cluster->election->elect(true)];
        }

        if (! empty($data['rewind'])) {
            $cluster->updatePeer($data['from'], ['acked_seq' => 0, 'last_error' => 'rewind']);
        }

        // Only what this one misses, not a heartbeat for everybody
        if (! empty($data['only'])) {
            if ($cluster->isPrimary()) {
                $cluster->replication->pushAll([$data['from']]);
            }

            return ['majority' => null];
        }

        return ['majority' => $cluster->beat()];
    }
}
