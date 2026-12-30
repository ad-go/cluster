<?php

declare(strict_types=1);

use CI4Cluster\Controllers\ApiController;
use CI4Cluster\Controllers\BalanceController;
use CI4Cluster\Controllers\ControlController;
use CI4Cluster\Controllers\NodeController;
use CI4Cluster\Libraries\Endpoint;
use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// Node to node, authenticated by Shield's "cluster" authenticator
foreach (Endpoint::ACTIONS as $action) {
    $routes->post("cluster/{$action}", [[NodeController::class, 'answer'], $action], ['filter' => 'clusterNode']);
}

// For uptime monitors: no details, no authentication
$routes->get('cluster/health', [NodeController::class, 'health']);

// For hosting without SSH: periodic job and control page
$routes->get('cluster/tick', [ControlController::class, 'tick'], ['filter' => 'clusterTick']);
$routes->get('cluster/control', [ControlController::class, 'form'], ['filter' => 'clusterControl']);
$routes->post('cluster/control', [ControlController::class, 'run'], ['filter' => 'clusterControl']);

// For monitoring and scripts: Shield access token of a user with "cluster.manage"
$routes->get('cluster/api/status', [ApiController::class, 'status'], ['filter' => 'tokens']);
$routes->post('cluster/api/(promote|resync|seed|verify|files)', [ApiController::class, 'action/$1'], ['filter' => 'tokens']);

// For browsers, when visitors are balanced between the nodes (404 while it is off)
$routes->get('cluster/balance/ping', [BalanceController::class, 'ping']);
$routes->get('cluster/balance/start', [BalanceController::class, 'start']);
$routes->get('cluster/balance/worker', [BalanceController::class, 'worker']);
