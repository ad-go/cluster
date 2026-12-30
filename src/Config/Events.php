<?php

declare(strict_types=1);

use CI4Cluster\Cluster;
use CI4Cluster\Libraries\Capture;
use CI4Cluster\Exceptions\QuorumException;
use CodeIgniter\Events\Events;

// Changes are noted by triggers; a request that wrote something puts them in
// the log and delivers them before its answer goes out
Events::on('DBQuery', static function ($query): void {
    if (! $query->isWriteType()) {
        return;
    }

    Cluster::$dirty = true;

    // Where the database allows no triggers, the written table is remembered here
    if (Capture::$applying === 0 && config('Cluster')->nodes !== '') {
        service('cluster')->capture->seen($query);
    }
});

Events::on('post_system', static function (): void {
    if (! Cluster::$dirty || config('Cluster')->nodes === '') {
        return;
    }

    try {
        service('cluster')->flush();
    } catch (QuorumException $e) {
        // As with cluster()->write(): the visitor is told that the change is not safe yet
        if (! is_cli()) {
            $status   = config('Cluster')->unconfirmedStatus;
            $response = service('response')->setHeader('X-Cluster-Unconfirmed', '1')->setStatusCode($status);

            if ($status === 503) {
                $response->setHeader('Retry-After', '30')->setBody('Service temporarily unavailable, please try again in a few minutes.');
            }
        }
    } catch (Throwable $e) {
        log_message('error', 'cluster: cannot log the changes of this request: {message}', ['message' => $e->getMessage()]);
    }
});

Events::on('post_system', static function (): void {
    $done = match (true) {
        function_exists('fastcgi_finish_request')   => 'fastcgi_finish_request',
        function_exists('litespeed_finish_request') => 'litespeed_finish_request',
        default                                     => null,
    };
    $config = config('Cluster');

    if ($done === null || is_cli() || ! $config->tickOnRequests || $config->nodes === ''
        || str_starts_with(trim(service('request')->getUri()->getRoutePath(), '/'), 'cluster/')) {
        return;
    }

    register_shutdown_function(static function () use ($done): void {
        $done();

        try {
            service('cluster')->tick();
            service('cluster')->connector->run();
        } catch (Throwable $e) {
            log_message('warning', 'cluster tick: ' . $e->getMessage());
        }
    });
});

// How long each request took: a busy node sends visitors elsewhere
Events::on('post_system', static function (): void {
    if (! is_cli() && config('Cluster')->balance) {
        service('cluster')->balancer->finish();
    }
});

// What a command wrote goes to the replicas when the command ends, not at the next cycle
Events::on('post_command', static function (): void {
    if (! Cluster::$dirty || config('Cluster')->nodes === '') {
        return;
    }

    try {
        service('cluster')->flush();
    } catch (Throwable $e) {
        log_message('warning', 'cluster: the changes of this command wait for the next cycle: {message}', ['message' => $e->getMessage()]);
    }
});
