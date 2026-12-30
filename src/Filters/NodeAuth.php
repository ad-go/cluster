<?php

declare(strict_types=1);

namespace CI4Cluster\Filters;

use CI4Cluster\Authentication\NodeAuthenticator;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class NodeAuth implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $result = auth('cluster')->getAuthenticator()->attempt([
            'token' => $request->getHeaderLine(NodeAuthenticator::HEADER),
            'body'  => (string) $request->getBody(),
        ]);

        return $result->isOK() ? null : service('response')->setStatusCode(401)->setJSON(['status' => 'unauthorized']);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
