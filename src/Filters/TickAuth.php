<?php

declare(strict_types=1);

namespace CI4Cluster\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * The tick URL: "Authorization: Bearer <tickToken>", or ?key= for cron services
 * that can only call an address.
 */
class TickAuth implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $token = preg_match('/^Bearer\s+(\S+)$/', $request->getHeaderLine('Authorization'), $m) === 1
            ? $m[1]
            : (string) $request->getGet('key');

        return auth('cluster')->getAuthenticator()->attempt(['tick' => $token])->isOK()
            ? null
            : service('response')->setStatusCode(401)->setBody('unauthorized');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
