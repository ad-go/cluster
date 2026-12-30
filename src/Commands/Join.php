<?php

declare(strict_types=1);

namespace CI4Cluster\Commands;

use CI4Cluster\Libraries\Installer;
use CodeIgniter\CLI\CLI;

/**
 * For a server behind a NAT installed with Composer: what the "join an existing
 * cluster" form of cluster-setup.php does, from the command line.
 */
class Join extends AbstractCommand
{
    protected $name        = 'cluster:join';
    protected $description = 'Joins a running cluster as a node behind a NAT (empty database; run cluster:setup first)';
    protected $usage       = 'cluster:join <nodeName> <peerUrl> [--url <localUrl>]';
    protected $arguments   = ['nodeName' => 'Name of this node', 'peerUrl' => 'Address of any node of the cluster'];
    protected $options     = ['--url' => 'Address of this node on its own network; default app.baseURL'];

    protected function handle(array $params): int
    {
        [$name, $peer] = [(string) ($params[0] ?? ''), (string) ($params[1] ?? '')];

        if ($name === '' || $peer === '') {
            CLI::error($this->usage);

            return EXIT_ERROR;
        }

        if (config('Cluster')->nodes !== '') {
            CLI::error('This node already has cluster.nodes in .env: it is part of a cluster.');

            return EXIT_ERROR;
        }

        // Not an argument: it would show in the list of processes
        $key = (string) (getenv('CLUSTER_KEY') ?: CLI::prompt('Cluster key'));
        $url = (string) (CLI::getOption('url') ?? config('App')->baseURL);
        $db  = config('Database')->{config('Database')->defaultGroup};

        if (! defined('CLUSTER_SETUP_AS_LIBRARY')) {
            define('CLUSTER_SETUP_AS_LIBRARY', true);
        }

        require_once dirname(__DIR__, 2) . '/setup/cluster-setup.php';

        // With two-way tables the database stays: what the node would be sent
        // (natIncludeTables) must not be in it. A node let in this way is behind a NAT
        $cluster = config('Cluster');
        $two     = array_map(static fn (string $entry): string => trim(explode(':', $entry)[0]), $cluster->twoWayTables);
        $keeps   = $two !== [] && $cluster->natExcludeTables === []
            ? ['receives' => array_values(array_diff($cluster->natIncludeTables, $two))]
            : [];

        $joined = (new \ClusterSetup(FCPATH))->enter($keeps + [
            'name'     => $name, 'url' => $url, 'peer' => $peer, 'key' => $key,
            'dbDriver' => $db['DBDriver'], 'dbName' => $db['database'], 'dbHost' => $db['hostname'] ?? '',
            'dbPort'   => $db['port'] ?? '', 'dbUser' => $db['username'] ?? '', 'dbPass' => $db['password'] ?? '',
        ]);

        foreach ($joined['steps'] as [$label, $ok, $detail]) {
            CLI::write(($ok ? 'ok   ' : 'FAIL ') . $label . ($detail === '' ? '' : ': ' . $detail), $ok ? 'green' : 'red');
        }

        // .env has changed, this process has read the old one
        $config             = config('Cluster');
        $config->nodeName   = $joined['name'];
        $config->nodes      = $joined['nodes'];
        $config->clusterKey = $joined['key'];

        foreach ((new Installer(service('cluster')))->install($joined['primary']) as $line) {
            CLI::write($line);
        }

        CLI::write('Joined. Run "php spark cluster:connect" every minute (cron, or the Windows task scheduler).', 'green');

        return EXIT_SUCCESS;
    }
}
