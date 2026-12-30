<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Spreads visitors over the nodes (Config\Cluster::$balance).
 *
 * A browser that opens a page is first sent to a small start page, which
 * measures every node from where the visitor is and goes on to the best one.
 * A service worker keeps that page in the browser, so it still opens when
 * this node is down. On top of that a node that is busy or unhealthy sends
 * page loads to a better node itself, at most once per visit.
 *
 * Only page loads typed or clicked by a person are moved: never forms, AJAX,
 * API calls, robots, or requests passed on by another node.
 */
class Balancer
{
    private const COOKIE = 'cluster_node_ok';
    private const LOAD   = 'cluster_balance_load';
    private const PEERS  = 'cluster_balance_peers';

    /** Marks an address the start page (_cn) or a busy node (_hop) has sent the visitor to */
    private const ARRIVED = '_cn';
    private const HOPPED  = '_hop';

    private float $started = 0.0;

    public function __construct(private readonly Cluster $cluster)
    {
    }

    public function enabled(): bool
    {
        return $this->cluster->config->balance && $this->cluster->config->nodes !== '' && ! $this->cluster->isNat();
    }

    /**
     * Null = go on here. Otherwise a redirect to the start page or to a better node.
     */
    public function handle(RequestInterface $request): ?ResponseInterface
    {
        $path = trim($request->getUri()->getRoutePath(), '/');

        if (! $this->enabled() || str_starts_with($path, 'cluster/')) {
            return null;
        }

        $this->started = microtime(true);

        if (strtoupper($request->getMethod()) !== 'GET'
            || $request->getHeaderLine('Sec-Fetch-Mode') !== 'navigate'
            || $request->hasHeader(Proxy::HEADER)) {
            return null;
        }

        $config = $this->cluster->config;

        if ($request->getGet(self::ARRIVED) !== null) {
            setcookie(self::COOKIE, '1', [
                'expires' => time() + $config->balanceRecheck, 'path' => '/', 'samesite' => 'Lax', 'secure' => $request->isSecure(),
            ]);
        } elseif (! isset($_COOKIE[self::COOKIE])) {
            $query = $request->getUri()->getQuery();

            return $this->redirect(site_url('cluster/balance/start') . '?to=' . rawurlencode('/' . $path . ($query === '' ? '' : '?' . $query)));
        }

        // Correction by the server, at most once per visit
        if ($request->getGet(self::HOPPED) !== null
            || (! $config->balanceSharedCookies && isset($_COOKIE[config('Session')->cookieName]))) {
            return null;
        }

        $healthy = $this->healthy();
        $load    = $this->load();

        if ($healthy && $load < $config->balanceBusyMs) {
            return null;
        }

        $url = self::choose($healthy, $load, $this->peers(), $config->balanceGain);

        if ($url === null) {
            return null;
        }

        $query = [self::ARRIVED => 1, self::HOPPED => 1] + (array) $request->getGet();

        return $this->redirect(rtrim($url, '/') . '/' . $path . '?' . http_build_query($query));
    }

    /**
     * After the response: how long this request took goes into the average.
     */
    public function finish(): void
    {
        if ($this->started > 0) {
            $ms = (microtime(true) - $this->started) * 1000;
            // moving average; forgotten after a quiet minute
            cache()->save(self::LOAD, (int) round(0.8 * $this->load() + 0.2 * $ms), 60);
            $this->started = 0.0;
        }
    }

    /**
     * What a node tells browsers and the other nodes about itself.
     *
     * @return array{ok: bool, busy: int}
     */
    public function ping(): array
    {
        return ['ok' => $this->healthy(), 'busy' => $this->load()];
    }

    /**
     * The node to send a visitor to, or null to keep them here.
     *
     * @param array<string, array{url: string, ok: bool, busy: int}> $peers
     */
    public static function choose(bool $healthy, int $load, array $peers, float $gain): ?string
    {
        $best = null;

        foreach ($peers as $peer) {
            if ($peer['ok'] && ($best === null || $peer['busy'] < $best['busy'])) {
                $best = $peer;
            }
        }

        if ($best === null || ($healthy && $best['busy'] > $load * $gain)) {
            return null;
        }

        return $best['url'];
    }

    /** Average response time of this node, in ms */
    private function load(): int
    {
        return (int) cache(self::LOAD);
    }

    private function healthy(): bool
    {
        try {
            return $this->cluster->healthy();
        } catch (Throwable) {
            return false;
        }
    }

    private function redirect(string $url): ResponseInterface
    {
        return service('response')->setStatusCode(302)->setHeader('Location', $url)->setHeader('Cache-Control', 'no-store');
    }

    /**
     * Asks all other nodes at once, one second at most; kept balancePeerTtl seconds.
     *
     * @return array<string, array{url: string, ok: bool, busy: int}>
     */
    private function peers(): array
    {
        $cached = cache(self::PEERS);

        if (is_array($cached)) {
            return $cached;
        }

        $nodes = $this->cluster->publicNodes();
        unset($nodes[$this->cluster->nodeName()]);

        $multi   = curl_multi_init();
        $handles = $peers = [];

        foreach ($nodes as $name => $url) {
            $handles[$name] = curl_init($url . 'cluster/balance/ping');
            curl_setopt_array($handles[$name], [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 1000]);
            curl_multi_add_handle($multi, $handles[$name]);
        }

        do {
            curl_multi_exec($multi, $running);

            if ($running > 0 && curl_multi_select($multi, 0.2) === -1) {
                usleep(1000);
            }
        } while ($running > 0);

        foreach ($handles as $name => $curl) {
            $data         = json_decode((string) curl_multi_getcontent($curl), true);
            $peers[$name] = ['url' => $nodes[$name], 'ok' => (bool) ($data['ok'] ?? false), 'busy' => (int) ($data['busy'] ?? 0)];
            curl_multi_remove_handle($multi, $curl);
        }

        curl_multi_close($multi);
        cache()->save(self::PEERS, $peers, $this->cluster->config->balancePeerTtl);

        return $peers;
    }
}
