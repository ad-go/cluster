<?php

declare(strict_types=1);

namespace CI4Cluster\Controllers;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * JSON API, behind Shield's "tokens" filter. The token needs the scope
 * "cluster.manage" and its user the permission of the same name.
 * Each node answers for itself.
 */
class ApiController extends Controller
{
    public function status(): ResponseInterface
    {
        return $this->allowed() ? $this->response->setJSON(service('cluster')->status()) : $this->forbidden();
    }

    public function action(string $action): ResponseInterface
    {
        if (! $this->allowed()) {
            return $this->forbidden();
        }

        $cluster = service('cluster');

        if ($action === 'promote') {
            $problems = $cluster->election->promote();

            return $this->response->setStatusCode($problems === [] ? 200 : 409)->setJSON(['problems' => $problems]);
        }

        // Runs as a job, repeated until it succeeds
        $cluster->queue('cluster-' . $action);

        return $this->response->setStatusCode(202)->setJSON(['queued' => $action]);
    }

    private function allowed(): bool
    {
        $user = auth('tokens')->user();

        return $user !== null && $user->tokenCan('cluster.manage') && $user->can('cluster.manage');
    }

    private function forbidden(): ResponseInterface
    {
        return $this->response->setStatusCode(403)->setJSON(['error' => 'forbidden']);
    }
}
