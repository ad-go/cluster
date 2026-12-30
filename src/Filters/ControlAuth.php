<?php

declare(strict_types=1);

namespace CI4Cluster\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * The control page: a Shield session with "cluster.manage" (plus CSRF), or,
 * while Config\Cluster::$controlByKey is on, the cluster key sent by POST.
 */
class ControlAuth implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $config = config('Cluster');

        if (! $config->controlEnabled) {
            return service('response')->setStatusCode(404);
        }

        $post    = strtoupper($request->getMethod()) === 'POST';
        $blocked = 'cluster-block-' . md5((string) $request->getIPAddress());
        $refuse  = static fn (int $status) => service('response')->setStatusCode($status)->setBody(lang('Cluster.denied'));

        // Too many wrong keys: refused at once, without holding a PHP worker
        if ($post && cache($blocked) !== null) {
            return $refuse(429)->setHeader('Retry-After', '60');
        }

        // The empty form holds no data; it is public only while the key works
        if (! $post && $config->controlByKey) {
            return null;
        }

        if ($post && $config->controlByKey
            && auth('cluster')->getAuthenticator()->attempt(['key' => (string) $request->getPost('key')])->isOK()) {
            return null;
        }

        try {
            if (auth('session')->loggedIn() && auth('session')->user()->can('cluster.manage')) {
                if ($post) {
                    service('security')->verify($request);
                }

                return null;
            }
        } catch (Throwable) {
            // not installed yet, or a bad CSRF token
        }

        if ($post && ! service('throttler')->check('cluster-' . md5((string) $request->getIPAddress()), max(1, $config->maxKeyAttempts), MINUTE)) {
            cache()->save($blocked, 1, MINUTE);

            return $refuse(429)->setHeader('Retry-After', '60');
        }

        return $refuse(403);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
