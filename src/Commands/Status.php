<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CodeIgniter\CLI\CLI;

class Status extends AbstractCommand
{
    protected $name        = 'cluster:status';
    protected $description = 'Shows the state of this node';
    protected $usage       = 'cluster:status';

    protected function handle(array $params): int
    {
        $status = service('cluster')->status();
        $peers  = array_map(static fn (array $p): array => [$p['name'], $p['url'] . (($p['ip'] ?? '') === '' ? '' : " ({$p['ip']})"), $p['acked_seq'], $p['last_error'] ?? ''], $status['peers']);
        CLI::write("node={$status['node']} role={$status['role']} primary={$status['primary_name']} epoch={$status['epoch']} head={$status['head']}");
        CLI::table($peers, ['Peer', 'URL', 'Acked', 'Last error']);

        return EXIT_SUCCESS;
    }
}
