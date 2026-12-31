<?php

declare(strict_types=1);

namespace CI4Cluster\Libraries;

use CI4Cluster\Cluster;
use CI4Cluster\Exceptions\ClusterException;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use Config\Migrations;
use Throwable;

/**
 * Sets up a node without a command line: the same .env (except nodeName and
 * database) on all nodes, one click on each. A cluster may start with a single
 * node and grow one node at a time (setup/cluster-setup.php does it).
 */
class Installer
{
    public function __construct(private readonly Cluster $cluster)
    {
    }

    /**
     * @param string|null $joinPrimary for a node added to a running cluster: its primary
     *
     * @return list<string>
     */
    public function install(?string $joinPrimary = null): array
    {
        $config = $this->cluster->config;
        $nodes  = $this->cluster->nodes();
        $me     = $this->cluster->nodeName();

        if (strlen($config->clusterKey) < 32) {
            throw new ClusterException('cluster.clusterKey must have at least 32 characters.');
        }

        if (! isset($nodes[$me])) {
            throw new ClusterException('cluster.nodes must list all nodes, this one included.');
        }

        $db = $this->cluster->connection();

        // Some hosting still creates MyISAM tables unless asked otherwise
        if ($db->DBDriver === 'MySQLi') {
            $db->query('SET SESSION default_storage_engine = InnoDB');
        }

        try {
            $joins = $this->cluster->state()['role'] === 'none';
        } catch (Throwable) {
            $joins = true; // no tables yet
        }

        // All namespaces: Shield, Settings, Queue, Cluster and the application.
        // With two-way tables the database is the application's own: only the
        // tables of the cluster, of its queue and of the settings are added to it
        foreach ($this->cluster->twoWay() === [] ? [null] : ['CodeIgniter\\Settings', 'CodeIgniter\\Queue', 'CI4Cluster'] as $namespace) {
            service('migrations')->setNamespace($namespace)->latest();
        }

        $this->queueTables($db);
        $log = [lang('Cluster.migrated')];

        $this->requireTransactions();

        unset($nodes[$me]);
        $this->cluster->setPeers($nodes);

        foreach (array_keys($nodes) as $name) {
            $log[] = lang('Cluster.peerSaved', [$name]);
        }

        $first = $this->cluster->state()['role'] === 'none';

        if ($first) {
            // The first node of the list starts as primary, unless the cluster already has one
            $primary = $joinPrimary ?? array_key_first($this->cluster->publicNodes())
                ?? throw new ClusterException('A node behind a NAT cannot be the first of a cluster.');
            $this->cluster->setState($primary === $me
                ? ['role' => 'primary', 'primary_name' => $me, 'epoch' => 1]
                : ['role' => 'replica', 'primary_name' => $primary, 'leader_seen' => time()]);
        }

        // From here on every write to a replicated table is noticed (primary) or refused (replica)
        $this->cluster->capture->install();

        if ($first) {
            $this->cluster->capture->baseline();
        }
        $schema = $this->cluster->capture->schema();
        $log[]  = lang('Cluster.tablesFound', [count($schema['tables'])]);

        if ($schema['mode'] === 'queries') {
            $log[] = lang('Cluster.captureQueries');
        }

        // A node that was in the cluster before may have been written to since:
        // its place in the log says nothing about its data
        $head = $this->cluster->state()['head'];

        if ($joinPrimary !== null && ($joins || $head === 0)) {
            $this->cluster->setState(['sync' => $head === 0 ? 'loading' : 'copy', 'load_pos' => 0]);
            $this->cluster->ensureResync();
        }

        return $log;
    }

    /**
     * An application that renamed the queue's tables has their migrations on
     * record and nothing under the names the queue looks for: they are run again,
     * with a history of their own.
     */
    private function queueTables(BaseConnection $db): void
    {
        if ($db->tableExists('queue_jobs', false)) {
            return;
        }

        $own        = clone config(Migrations::class);
        $own->table = 'cluster_migrations';

        (new MigrationRunner($own, $db))->setNamespace('CodeIgniter\\Queue')->latest();
        $db->resetDataCache();
    }

    /**
     * MyISAM has neither transactions nor row locks: nothing here would hold.
     */
    private function requireTransactions(): void
    {
        $db = $this->cluster->connection();

        if ($db->DBDriver !== 'MySQLi') {
            return;
        }

        $tables = array_map($db->prefixTable(...), [...$this->cluster->tables(), 'cluster_state', 'cluster_mode', 'cluster_changes', 'cluster_log', 'cluster_peers']);
        $query  = $db->query('SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ?', [$tables]);
        $wrong  = [];

        foreach ($query === false ? [] : $query->getResultArray() as $row) {
            if (strcasecmp((string) $row['engine'], 'InnoDB') !== 0) {
                $wrong[] = "{$row['name']} ({$row['engine']})";
            }
        }

        if ($wrong !== []) {
            throw new ClusterException('These tables must use the InnoDB engine: ' . implode(', ', $wrong));
        }
    }
}
