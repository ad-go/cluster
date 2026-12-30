<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Authentication\NodeAuthenticator;
use CI4Cluster\Cluster;
use CI4Cluster\Config\Cluster as ClusterConfig;
use CI4Cluster\Exceptions\ClusterException;
use CI4Cluster\Jobs\ResyncNode;
use CodeIgniter\HTTP\IncomingRequest;
use CurlHandle;
use Throwable;

/**
 * A node behind a NAT ("name=nat" in cluster.nodes) is a node like any other,
 * only that it opens all the connections: it keeps one request open to every
 * reachable node, receives through it what would have been sent to its address,
 * and sends the replies back.
 *
 * It does not vote, is never the primary and is not counted in a majority: the
 * cluster is as safe without it as with it.
 */
class Connector
{
    /** Seconds a node that did not answer is left alone, doubled each time up to the last value */
    private const RETRY = [1, 2, 4, 8, 15];

    /** Seconds between opening the connection and asking for a delivery through it */
    private const AFTER = 0.05;

    /** This PHP process has done its share */
    private bool $ran = false;

    public function __construct(private readonly Cluster $cluster)
    {
    }

    public function mailbox(): Mailbox
    {
        return new Mailbox($this->cluster->directory());
    }

    // -------------------------------------------------- on a reachable node

    /** New entries in the log: the nodes behind a NAT that are connected may have them */
    public function wake(): void
    {
        foreach ($this->cluster->peers() as $peer) {
            if ($peer['url'] === ClusterConfig::NAT) {
                $this->mailbox()->wake($peer['name']);
            }
        }
    }

    /**
     * The request a node behind a NAT keeps open here: answered when there is
     * something for it, or when natWait has passed.
     */
    public function hold(array $data): array
    {
        $from = (string) $data['from'];

        if (! $this->cluster->isNat($from)) {
            return ['status' => 'not behind a NAT'];
        }

        $config  = $this->cluster->config;
        $mailbox = $this->mailbox();
        $mailbox->exclude($from, array_values(array_filter((array) ($data['without'] ?? []), is_string(...))));
        $request = service('request');
        $mailbox->here($from, $request instanceof IncomingRequest ? $request->getIPAddress() : '');
        $mailbox->replies($from, (array) ($data['replies'] ?? []));
        $mailbox->clean($from);

        $until = microtime(true) + min((float) ($data['seconds'] ?? 0), $config->natWait);
        $due   = INF;
        $reply = ['status' => 'ok', 'due' => false, 'items' => []];

        if ($this->cluster->isPrimary()) {
            // Something changed while it was away
            if (($data['nodes'] ?? '') !== $config->nodes) {
                $reply['nodes'] = ['list' => $config->nodes, 'signature' => NodeAuthenticator::header($this->cluster->nodeName(), $config->nodes)];
            }

            // "busy": being served right now; only what is written from then on matters
            if (empty($data['busy'])) {
                $mailbox->woken($from); // before looking at the log
                $peer = $this->cluster->peer($from);
                $due  = $peer['last_error'] !== null || (int) $peer['acked_seq'] < $this->cluster->state()['head']
                    ? 0
                    : (int) $peer['contact_at'] + $config->heartbeatSeconds;
            }
        }

        // Hosting counts the open connections
        $this->cluster->connection()->close();
        $seen = 0;

        while (true) {
            if (time() !== $seen) {
                $mailbox->here($from);
                $seen = time();
            }

            $reply['items'] = $mailbox->take($from);
            $reply['due']   = time() >= $due || $mailbox->woken($from);

            if ($reply['items'] !== [] || $reply['due'] || isset($reply['nodes']) || microtime(true) >= $until) {
                return $reply;
            }

            usleep(50_000);
        }
    }

    // --------------------------------------------- on the node behind a NAT

    /**
     * Keeps the connections open for about natRun seconds. Called by every tick;
     * only one runs at a time.
     */
    public function run(?float $seconds = null): void
    {
        if ($this->ran || ! $this->cluster->isNat()) {
            return;
        }

        $this->ran = true;
        $lock      = fopen($this->cluster->directory() . 'connector.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }

        $seconds ??= $this->cluster->config->natRun;
        set_time_limit((int) $seconds + 120);

        try {
            $this->exclusions();
            $this->loop(microtime(true) + $seconds);
        } catch (Throwable $e) {
            log_message('error', 'cluster: the connection to the other nodes stopped: {message}', ['message' => $e->getMessage()]);
        } finally {
            fclose($lock);
        }
    }

    /**
     * natExcludeTables or natIncludeTables changed: a table no longer followed loses its triggers; one
     * followed again misses rows nobody sent, which only a full copy brings.
     */
    private function exclusions(): void
    {
        $file  = $this->cluster->directory() . 'nat-exclude.json';
        $now   = $this->cluster->excludedTables();
        $known = (array) json_decode((string) @file_get_contents($file), true);
        $rule  = $this->cluster->tableRule();

        if ($known === $rule) {
            return;
        }

        $this->cluster->capture->refresh();

        // Is anything followed now that was left out before?
        $only = static fn (array $list): bool => str_starts_with((string) ($list[0] ?? ''), '+');
        $more = $known !== [] && ($only($known)
            ? ! $only($rule) || array_diff($rule, $known) !== []
            : $only($rule) || array_diff($known, $rule) !== []);

        if ($more && $this->cluster->state()['role'] === 'replica') {
            $this->cluster->snapshot->discard();

            if (in_array($this->cluster->state()['sync'], ['ok', 'behind'], true)) {
                $this->cluster->setState(['sync' => 'copy']);
            }

            $this->cluster->queue(ResyncNode::NAME);
        }

        file_put_contents($file, json_encode($rule));
        log_message('notice', 'cluster: tables not followed by this node: {tables}', ['tables' => $now === [] ? '-' : implode(', ', $now)]);
    }

    private function loop(float $until): void
    {
        $config   = $this->cluster->config;
        $settings = new class () {
            public int $changed = 0;
            public ?string $database = null;
        };
        $this->settings($settings);
        $this->cluster->keepConnection();

        $multi = curl_multi_init();
        /** @var array<int, array{0: string, 1: string, 2: CurlHandle}> $active kind, node, handle */
        $active  = [];
        $waiting = $beating = $again = $soon = $replies = $retry = $failed = [];

        $start = function (string $kind, string $node, string $path, array $data, int $timeout) use ($multi, &$active): void {
            $peer = $this->cluster->peer($node);
            $curl = $this->cluster->replication->request($peer, $path, $data, $timeout);

            // Without TLS a new connection costs nothing, and small servers serve one connection
            // per process: the request kept open must not stand behind the other one
            if (str_starts_with($peer['url'], 'http://')) {
                curl_setopt_array($curl, [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true]);
            }

            curl_multi_add_handle($multi, $curl);
            $active[spl_object_id($curl)] = [$kind, $node, $curl];
        };

        // The log and the heartbeat are pushed by the primary when asked: through the connection open to it
        $beat = function (string $node) use (&$beating, &$again, &$soon, $config): void {
            if (isset($beating[$node])) {
                $again[$node] = true;
            } elseif (! $config->stopped) {
                $beating[$node] = true;
                $soon[$node]    = microtime(true) + self::AFTER;
                unset($again[$node]);
            }
        };

        while (true) {
            $now   = microtime(true);
            $goOn  = $this->settings($settings);
            $until = $goOn ? $until : min($until, $now);

            foreach (array_keys($this->cluster->publicNodes()) as $node) {
                // At the end only the replies still to be delivered go out
                if (isset($waiting[$node]) || ($retry[$node] ?? 0) > $now || ($now >= $until - 1 && empty($replies[$node]))) {
                    continue;
                }

                $seconds = max(0, min($config->natWait, (int) ($until - $now)));

                try {
                    $start('wait', $node, 'cluster/wait', [
                        'seconds' => $seconds, 'replies' => (object) ($replies[$node] ?? []), 'nodes' => $config->nodes,
                        'without' => $this->cluster->tableRule(),
                        'busy'    => isset($beating[$node]) || $config->stopped,
                    ], $seconds + $config->timeout);
                    $waiting[$node] = true;
                    unset($replies[$node]);
                } catch (Throwable) {
                    $retry[$node] = $now + 5; // not a peer yet
                }
            }

            foreach ($soon as $node => $time) {
                if ($time <= microtime(true)) {
                    unset($soon[$node]);
                    $start('beat', $node, 'cluster/beat', ['only' => true], $config->forwardTimeout);
                }
            }

            if ($active === []) {
                if ($now >= $until - 1) {
                    break;
                }

                usleep(200_000);

                continue;
            }

            curl_multi_exec($multi, $running);
            $done = [];

            while ($info = curl_multi_info_read($multi)) {
                [$kind, $node, $curl] = $active[spl_object_id($info['handle'])];
                unset($active[spl_object_id($info['handle'])]);
                $reply  = json_decode((string) curl_multi_getcontent($curl), true);
                $done[] = [$kind, $node, curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200 && is_array($reply) ? $reply : null];
                curl_multi_remove_handle($multi, $curl);
            }

            if ($done === []) {
                if (curl_multi_select($multi, $soon === [] ? 0.5 : 0.01) === -1) {
                    usleep(1000);
                }

                continue;
            }

            foreach ($done as [$kind, $node, $reply]) {
                if ($kind === 'beat') {
                    unset($beating[$node]);

                    if (isset($again[$node]) && $reply !== null && microtime(true) < $until) {
                        $beat($node);
                    }

                    continue;
                }

                unset($waiting[$node]);

                if (($reply['status'] ?? '') !== 'ok') {
                    $failed[$node] = ($failed[$node] ?? -1) + 1;
                    $retry[$node]  = microtime(true) + self::RETRY[min($failed[$node], count(self::RETRY) - 1)];

                    continue;
                }

                unset($failed[$node], $retry[$node]);

                if (isset($reply['nodes'])) {
                    $this->nodes((array) $reply['nodes']);
                }

                if (! empty($reply['due']) && microtime(true) < $until) {
                    $beat($node);
                }

                foreach ((array) ($reply['items'] ?? []) as $item) {
                    $replies[$node][$item['id']] = $this->handle($item);
                }
            }
        }

        curl_multi_close($multi);
    }

    /** One request from another node: answered as if it had come to this node's address */
    private function handle(array $item): array
    {
        $path = (string) ($item['path'] ?? '');
        $body = (string) base64_decode((string) ($item['body'] ?? ''), true);

        try {
            if (preg_match('#^cluster/([a-z]+)$#', $path, $m) === 1 && in_array($m[1], Endpoint::ACTIONS, true) && $m[1] !== 'wait') {
                [$code, $reply] = $this->cluster->endpoint->signed($m[1], $body, (array) ($item['headers'] ?? []));
                $reply          = json_encode($reply, JSON_THROW_ON_ERROR);
            } elseif (preg_match('#^cluster-setup\.php\?op=node-[a-z]+$#', $path) === 1) {
                [$code, $reply] = $this->setup($path, $body, (array) ($item['headers'] ?? []));
            } else {
                [$code, $reply] = [404, ''];
            }
        } catch (Throwable $e) {
            log_message('error', 'cluster: {path} from another node failed: {message}', ['path' => $path, 'message' => $e->getMessage()]);
            [$code, $reply] = [500, ''];
        }

        return ['code' => $code, 'body' => base64_encode($reply)];
    }

    /**
     * The administration page is a script of its own, which checks the
     * signature itself: this node calls it at its own address.
     *
     * @return array{0: int, 1: string}
     */
    private function setup(string $path, string $body, array $headers): array
    {
        $curl = curl_init(rtrim(config('App')->baseURL, '/') . '/' . $path);
        curl_setopt_array($curl, [
            CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => array_map(strval(...), $headers), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT    => $this->cluster->config->forwardTimeout, CURLOPT_CONNECTTIMEOUT => $this->cluster->config->connectTimeout,
        ]);
        $reply = curl_exec($curl);
        $code  = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return $reply === false
            ? [502, json_encode(['ok' => false, 'error' => 'The node does not reach itself at ' . config('App')->baseURL . ': ' . curl_error($curl)])]
            : [$code, (string) $reply];
    }

    /** The node list changed while this node was away: signed by the primary */
    private function nodes(array $new): void
    {
        $list   = (string) ($new['list'] ?? '');
        $result = auth('cluster')->getAuthenticator()->check(['token' => (string) ($new['signature'] ?? ''), 'body' => $list]);
        $nodes  = $this->cluster->parse($list);

        if (! $result->isOK() || ! isset($nodes[$this->cluster->nodeName()]) || $list === $this->cluster->config->nodes) {
            return;
        }

        $this->cluster->saveNodes($nodes);
        log_message('notice', 'cluster: the list of nodes was updated: {list}', ['list' => $list]);
    }

    /**
     * This runs for a minute, and the administration page may change .env in
     * the meantime. False when the database or what is excluded is another: a new process is needed.
     */
    private function settings(object $known): bool
    {
        $file = ROOTPATH . '.env';
        clearstatcache(true, $file);

        if ($known->changed === ($changed = (int) @filemtime($file)) && $changed < time() - 2) {
            return true;
        }

        $known->changed = $changed;
        $env            = (string) @file_get_contents($file);
        $value          = static fn (string $name): string => preg_match('/^\s*' . preg_quote($name, '/') . '\s*=\s*(["\']?)(.*?)\1\s*$/m', $env, $m) === 1 ? $m[2] : '';
        $database       = preg_match_all('/^\s*(?:database\.|cluster[._]nat(?:Ex|In)clude).*$/m', $env, $m) > 0 ? implode("\n", $m[0]) : '';

        if ($value('cluster.nodes') !== '') {
            $this->cluster->config->nodes = $value('cluster.nodes');
        }

        $this->cluster->config->stopped = $value('cluster.stopped') === 'true';
        $same                           = $known->database === null || $known->database === $database;
        $known->database                = $database;

        return $same && $this->cluster->isNat();
    }
}
