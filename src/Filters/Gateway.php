<?php

declare(strict_types=1);

namespace CI4Cluster\Filters;

use CI4Cluster\Libraries\Proxy;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * The PHP "load balancer": sends visitors to a good node (Config\Cluster::$balance),
 * then each node answers what it safely can and passes the rest to the primary. cluster:setup puts it first in Config\Filters::$required['before'].
 */
class Gateway implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        if (is_cli()) {
            return null;
        }

        // Where PHP runs as CGI, Apache passes this header under another name
        if (! $request->hasHeader('Authorization') && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $request->setHeader('Authorization', (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }

        // Nodes and API tokens prove themselves with a signature or a token and
        // have no form to carry a CSRF token: an application-wide CSRF filter
        // would silently stop replication
        if (preg_match('#^cluster/(?!control)#', trim($request->getUri()->getRoutePath(), '/')) === 1) {
            $this->withoutCsrf();
        }

        $cluster = service('cluster');

        // It writes its own database: nothing of it goes elsewhere
        if ($cluster->twoWay() !== [] && preg_match('#^cluster/#', trim($request->getUri()->getRoutePath(), '/')) !== 1) {
            return null;
        }

        // First where the visitor should be, then where the request is executed
        return $cluster->balancer->handle($request) ?? (new Proxy($cluster))->handle($request);
    }

    /** This filter is "required", so it runs before the others are chosen */
    private function withoutCsrf(): void
    {
        $filters = config('Filters');

        foreach ($filters->globals['before'] ?? [] as $key => $value) {
            if ($key === 'csrf' || $value === 'csrf') {
                unset($filters->globals['before'][$key]);
            }
        }

        foreach ($filters->methods as $method => $list) {
            $filters->methods[$method] = array_values(array_diff((array) $list, ['csrf']));
        }

        unset($filters->filters['csrf']);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
