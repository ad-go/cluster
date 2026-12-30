<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CodeIgniter\Events\Events;
use Throwable;

/**
 * Choosing the primary by majority.
 */
class Election
{
    public function __construct(private readonly Cluster $cluster)
    {
    }

    /**
     * Voter side.
     *
     * @return array{granted: bool, epoch: int, reason: string}
     */
    public function vote(array $request): array
    {
        return $this->cluster->transaction(function () use ($request): array {
            $config = $this->cluster->config;
            $state  = $this->cluster->state();
            $epoch  = (int) $request['epoch'];
            $refuse = static fn (string $reason): array => [
                'granted' => false, 'epoch' => max($state['epoch'], $state['voted_epoch']), 'reason' => $reason,
            ];

            // Asked for by the administrator: the checks on the primary are theirs
            $manual = ! empty($request['manual']);

            if (! $config->autoFailover && ! $manual) {
                return $refuse('automatic failover is off');
            }

            if ($epoch <= $state['epoch'] || $epoch < $state['voted_epoch']
                || ($epoch === $state['voted_epoch'] && $state['voted_for'] !== $request['from'])) {
                return $refuse('old epoch or already voted');
            }

            $alive = $state['role'] === 'primary'
                ? time() - $this->cluster->quorumAt() < $config->leaseSeconds
                : time() - $state['leader_seen'] < $config->electionTimeout;

            if ($alive && ! $manual) {
                return $refuse('the primary is alive');
            }

            // Written here and not yet in the log: nobody else has it
            if ($state['role'] === 'primary' && $manual && $this->cluster->capture->pending()) {
                return $refuse('changes are waiting to be logged');
            }

            if ([(int) $request['lastEpoch'], (int) $request['head']] < [$this->lastEpoch($state['head']), $state['head']]) {
                return $refuse('candidate is behind');
            }

            // Taking the new epoch fences the old primary off
            $this->cluster->setState([
                'role' => 'replica', 'primary_name' => '', 'epoch' => $epoch,
                'voted_epoch' => $epoch, 'voted_for' => $request['from'], 'leader_seen' => time(),
            ]);

            return ['granted' => true, 'epoch' => $epoch, 'reason' => ''];
        });
    }

    /**
     * Replica side, every cycle: if the primary is quiet ask it for a
     * heartbeat, and if it stays silent start an election.
     */
    public function watch(): string
    {
        $config = $this->cluster->config;
        $state  = $this->cluster->state();

        if ($state['role'] !== 'replica') {
            return 'not a replica';
        }

        // Its heartbeats come through the connection it keeps open
        if ($this->cluster->isNat()) {
            return 'behind a NAT';
        }

        if (time() - $state['leader_seen'] >= $config->heartbeatSeconds && $state['primary_name'] !== '') {
            try {
                $this->cluster->replication->send($this->cluster->peer($state['primary_name']), 'cluster/beat', []);
            } catch (Throwable) {
                // counted as silence
            }
        }

        if (time() - $this->cluster->state()['leader_seen'] < $config->electionTimeout) {
            return 'primary is alive';
        }

        // Spread candidates out so that two rarely ask at the same time
        usleep(random_int(0, $config->electionJitterMs) * 1000);

        return $this->elect() ? 'elected primary' : 'primary silent';
    }

    /**
     * Asks the others for their votes; primary if a majority agrees.
     *
     * @param bool $manual requested by the administrator: does not wait for the primary to be silent
     */
    public function elect(bool $manual = false): bool
    {
        $me = $this->cluster->nodeName();

        if ($this->cluster->config->stopped || $this->cluster->isNat()) {
            return false;
        }

        $request = $this->cluster->transaction(function () use ($me, $manual): ?array {
            $state  = $this->cluster->state();
            $config = $this->cluster->config;

            if ($state['role'] !== 'replica' || in_array($state['sync'], ['broken', 'loading'], true)) {
                return null;
            }

            if (! $manual && (! $config->autoFailover || $this->cluster->size() < 3
                || $state['epoch'] === 0 // never heard from a primary
                || time() - $state['leader_seen'] < $config->electionTimeout)) {
                return null;
            }

            $epoch = max($state['epoch'], $state['voted_epoch']) + 1;
            $this->cluster->setState(['voted_epoch' => $epoch, 'voted_for' => $me]);

            return ['epoch' => $epoch, 'lastEpoch' => $this->lastEpoch($state['head']), 'head' => $state['head'], 'manual' => $manual];
        });

        if ($request === null) {
            return false;
        }

        $start   = time();
        $granted = 0;
        $seen    = $request['epoch'];

        foreach ($this->askAll('cluster/vote', $request) as $reply) {
            $granted += ($reply['granted'] ?? false) ? 1 : 0;
            $seen = max($seen, (int) ($reply['epoch'] ?? 0));
        }

        if ($granted < $this->cluster->othersNeeded()) {
            // Next time, ask for an epoch nobody has used
            if ($seen > $request['epoch']) {
                $this->cluster->setState(['voted_epoch' => $seen, 'voted_for' => '']);
            }

            return false;
        }

        $won = $this->cluster->transaction(function () use ($request, $me, $start): bool {
            $state = $this->cluster->state();

            if ($state['voted_epoch'] !== $request['epoch'] || $state['voted_for'] !== $me || $state['epoch'] >= $request['epoch']) {
                return false;
            }

            $this->becomePrimary($request['epoch'], $start);

            return true;
        });

        if ($won) {
            log_message('notice', 'cluster: {node} is now primary (epoch {epoch})', ['node' => $me, 'epoch' => $request['epoch']]);
            Events::trigger('cluster.promoted', $request['epoch']);
            $this->cluster->beat();
        }

        return $won;
    }

    /**
     * Manual failover.
     *
     * @return list<string> reasons for not doing it (empty when promoted)
     */
    public function promote(bool $force = false): array
    {
        $state = $this->cluster->state();

        if ($state['role'] === 'primary') {
            return ['This node is already the primary.'];
        }

        if ($this->cluster->config->stopped) {
            return ['This node is stopped.'];
        }

        if ($this->cluster->isNat()) {
            return ['This node is behind a NAT: the others could not send it their writes.'];
        }

        if ($state['sync'] === 'loading') {
            return ['This node is being copied from the primary; its data is not complete.'];
        }

        if (! $force) {
            $problems = $state['sync'] === 'broken' ? ['This node is diverged; resync it first.'] : [];

            // Unreachable nodes are normal during a failover
            foreach ($this->askAll('cluster/status', []) as $name => $remote) {
                if ($remote['head'] > $state['head']) {
                    $problems[] = sprintf('%s is ahead (%d > %d).', $name, $remote['head'], $state['head']);
                }

                if ($name === $state['primary_name'] && $remote['role'] === 'primary') {
                    $problems[] = 'The primary is still reachable.';
                }
            }

            if ($problems !== []) {
                return $problems;
            }

            // Through a vote, so that two promotions can never share an epoch.
            // Two nodes cannot form a majority without the old primary.
            if ($this->cluster->size() >= 3) {
                return $this->elect(true) ? [] : ['A majority of the nodes did not agree: they are unreachable, ahead of this node, or voting for another.'];
            }
        }

        $this->cluster->transaction(function (): void {
            $state = $this->cluster->state();
            $this->becomePrimary(max($state['epoch'], $state['voted_epoch']) + 1, 0);
        });
        Events::trigger('cluster.promoted', $this->cluster->state()['epoch']);
        $this->cluster->beat();

        return [];
    }

    /**
     * The same question to every peer that votes, at once.
     *
     * @return array<string, array> answers, by name of those that answered
     */
    private function askAll(string $path, array $data): array
    {
        $requests = [];

        foreach ($this->cluster->voters() as $peer) {
            $requests[$peer['name']] = [$peer, $path, $data];
        }

        return array_filter($this->cluster->replication->sendAll($requests), is_array(...));
    }

    private function lastEpoch(int $head): int
    {
        return $head > 0 ? (int) ($this->cluster->replication->entry($head)['epoch'] ?? 0) : 0;
    }

    private function becomePrimary(int $epoch, int $quorumAt): void
    {
        $this->cluster->setState(['role' => 'primary', 'primary_name' => $this->cluster->nodeName(), 'epoch' => $epoch, 'quorum_at' => $quorumAt, 'sync' => 'ok']);

        // Optimistic positions: a replica that is behind answers "gap". The note
        // keeps every peer "lagging" until it has heard from the new primary.
        $this->cluster->connection()->table('cluster_peers')->where('name !=', '')->update([
            'acked_seq' => $this->cluster->state()['head'], 'contact_at' => 0, 'last_error' => 'not contacted since promotion',
        ]);
    }
}
