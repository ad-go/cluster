<?php

declare(strict_types=1);

namespace CI4Cluster\Database\Migrations;

use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;

class CreateClusterTables extends Migration
{
    public function __construct(?Forge $forge = null)
    {
        $group         = config('Cluster')->dbGroup;
        $this->DBGroup = $group === '' ? null : $group;

        parent::__construct($forge);
    }

    public function up()
    {
        $int  = ['type' => 'INTEGER', 'default' => 0];
        $time = ['type' => 'BIGINT', 'default' => 0];
        $name = ['type' => 'VARCHAR', 'constraint' => 64, 'default' => ''];

        // One row: the identity and position of this node
        $this->forge->addField([
            'id'           => ['type' => 'INTEGER'],
            'role'         => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'none'],
            'primary_name' => $name,
            'epoch'        => $int,
            'head'         => $int,
            'voted_epoch'  => $int,
            'voted_for'    => $name,
            'leader_seen'  => $time,
            'quorum_at'    => $time,
            'tick_at'      => $time,
            // ok, behind, copy, loading or broken
            'sync'         => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'ok'],
            // how far into the file a full copy has been loaded
            'load_pos'     => $time,
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('cluster_state');
        $this->db->table('cluster_state')->insert(['id' => 1]);

        // seq is assigned by the primary, never auto-generated: no gaps
        $this->forge->addField([
            'seq'        => ['type' => 'INTEGER'],
            'epoch'      => ['type' => 'INTEGER'],
            'tbl'        => ['type' => 'VARCHAR', 'constraint' => 64],
            'op'         => ['type' => 'VARCHAR', 'constraint' => 10],
            'pk'         => ['type' => 'VARCHAR', 'constraint' => 255],
            'pk_value'   => ['type' => 'VARCHAR', 'constraint' => 255],
            'payload'    => ['type' => $this->db->DBDriver === 'MySQLi' ? 'LONGTEXT' : 'TEXT', 'null' => true],
            'created_at' => ['type' => 'DATETIME'],
            // chained to the hash of the entry before
            'hash'       => ['type' => 'VARCHAR', 'constraint' => 64, 'default' => ''],
        ]);
        $this->forge->addPrimaryKey('seq');
        $this->forge->createTable('cluster_log');

        // What the triggers read: kept apart from cluster_state, which the
        // cluster locks for its own work
        $this->forge->addField([
            'id'       => ['type' => 'INTEGER'],
            'role'     => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'none'],
            'applying' => $int,
            // triggers or queries: how changes are noticed
            'capture'  => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'triggers'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('cluster_mode');
        $this->db->table('cluster_mode')->insert(['id' => 1]);

        // Rows changed on the primary and not yet in the log, noted by the triggers
        $this->forge->addField([
            'id'       => ['type' => 'BIGINT', 'auto_increment' => true],
            'op'       => ['type' => 'CHAR', 'constraint' => 1],
            'tbl'      => ['type' => 'VARCHAR', 'constraint' => 64],
            'pk_value' => ['type' => 'VARCHAR', 'constraint' => 255],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['op', 'tbl']);
        $this->forge->createTable('cluster_changes');

        // Without triggers: the fingerprint of every replicated row, to find what changed
        $this->forge->addField([
            'tbl'      => ['type' => 'VARCHAR', 'constraint' => 64],
            'pk_value' => ['type' => 'VARCHAR', 'constraint' => 255],
            'hash'     => ['type' => 'CHAR', 'constraint' => 32],
        ]);
        $this->forge->addPrimaryKey(['tbl', 'pk_value']);
        $this->forge->createTable('cluster_rows');

        $this->forge->addField([
            'name'         => ['type' => 'VARCHAR', 'constraint' => 64],
            'url'          => ['type' => 'VARCHAR', 'constraint' => 191],
            'acked_seq'    => $int,
            'contact_at'   => $time,
            'last_error'   => ['type' => 'TEXT', 'null' => true],
            'last_sync_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('name');
        $this->forge->createTable('cluster_peers');
    }

    public function down()
    {
        service('cluster')->capture->remove();
        $this->forge->dropTable('cluster_peers', true);
        $this->forge->dropTable('cluster_changes', true);
        $this->forge->dropTable('cluster_rows', true);
        $this->forge->dropTable('cluster_mode', true);
        $this->forge->dropTable('cluster_log', true);
        $this->forge->dropTable('cluster_state', true);
    }
}
