<?php

declare(strict_types=1);

namespace CI4Cluster\Controllers;

use CI4Cluster\Authentication\NodeAuthenticator;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Throwable;

/**
 * Endpoints for the other nodes, authenticated by the clusterNode filter.
 */
class NodeController extends Controller
{
    /**
     * Public, for uptime monitors and DNS health checks: says only yes or no.
     */
    public function health(): ResponseInterface
    {
        try {
            $healthy = service('cluster')->healthy();
        } catch (Throwable) {
            $healthy = false;
        }

        return $this->response->setStatusCode($healthy ? 200 : 503)->setHeader('Cache-Control', 'no-store')
            ->setContentType('text/plain')->setBody($healthy ? 'ok' : 'unavailable');
    }

    /** cluster/apply, cluster/beat...: see Endpoint */
    public function answer(string $action): ResponseInterface
    {
        [$status, $reply] = service('cluster')->endpoint->answer(
            $action,
            (string) $this->request->getBody(),
            $this->request->getHeaderLine(NodeAuthenticator::ENCODING),
            (string) auth('cluster')->getAuthenticator()->getUser()?->username,
        );

        return $this->response->setStatusCode($status)->setJSON($reply);
    }
}
