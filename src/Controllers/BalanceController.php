<?php

declare(strict_types=1);

namespace CI4Cluster\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * What browsers need for Config\Cluster::$balance. Public: it tells no more
 * than cluster/health does, plus the addresses of the nodes.
 */
class BalanceController extends Controller
{
    /**
     * Health and load of this node, for the start page and for the other nodes.
     */
    public function ping(): ResponseInterface
    {
        return $this->response
            ->setHeader('Access-Control-Allow-Origin', '*')
            ->setHeader('Cache-Control', 'no-store')
            ->setJSON($this->balancer()->ping());
    }

    /**
     * The page that measures the nodes and goes on to the best one.
     */
    public function start(): ResponseInterface
    {
        $this->balancer();

        return $this->response->setHeader('Cache-Control', 'no-cache')->setBody(view(
            config('Cluster')->views['balance'],
            ['config' => [
                'nodes'  => service('cluster')->publicNodes(),
                'ping'   => 'cluster/balance/ping',
                'start'  => $this->path('cluster/balance/start'),
                'worker' => $this->path('cluster/balance/worker'),
                'scope'  => $this->scope(),
                'none'   => lang('Cluster.balance.none'),
            ]],
            ['debug' => false],
        ));
    }

    /**
     * The service worker: keeps the start page in the browser, so that it
     * opens even when this node is down and can send the visitor to another.
     */
    public function worker(): ResponseInterface
    {
        $this->balancer();
        $start = json_encode($this->path('cluster/balance/start'), JSON_UNESCAPED_SLASHES);

        $script = <<<JS
            const CACHE = 'cluster-balance', START = {$start};

            self.addEventListener('install', e => {
              e.waitUntil(caches.open(CACHE).then(c => c.add(START)).then(() => self.skipWaiting()));
            });

            self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));

            self.addEventListener('fetch', e => {
              const req = e.request;
              // only page loads; forms (POST) are never repeated elsewhere
              if (req.mode !== 'navigate' || req.method !== 'GET' || new URL(req.url).pathname === START) return;

              e.respondWith((async () => {
                try {
                  const res = await fetch(req);
                  if (![502, 503, 504].includes(res.status)) return res;
                  return (await caches.match(START)) || res;
                } catch (err) {
                  const page = await caches.match(START);
                  if (page) return page;
                  throw err;
                }
              })());
            });

            JS;

        return $this->response
            ->setContentType('text/javascript')
            ->setHeader('Service-Worker-Allowed', $this->scope())
            ->setHeader('Cache-Control', 'no-cache')
            ->setBody($script);
    }

    private function balancer()
    {
        $balancer = service('cluster')->balancer;

        return $balancer->enabled() ? $balancer : throw PageNotFoundException::forPageNotFound();
    }

    private function path(string $route): string
    {
        return (string) parse_url(site_url($route), PHP_URL_PATH);
    }

    /** The folder of the application on the host: everything under it is balanced */
    private function scope(): string
    {
        return rtrim((string) parse_url(base_url(), PHP_URL_PATH), '/') . '/';
    }
}
