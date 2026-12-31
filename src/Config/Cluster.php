<?php

declare(strict_types=1);

namespace CI4Cluster\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Every property can be set in .env as "cluster.<name> = value". Lists are
 * comma separated: cluster.localPaths = "/,products*".
 */
class Cluster extends BaseConfig
{
    private const LISTS = ['localTables', 'localPaths', 'volatileColumns', 'stickyCookies', 'filePaths', 'fileExclude', 'natExcludeTables', 'natExcludeWritable', 'natIncludeTables', 'natIncludeWritable', 'twoWayTables', 'twoWayPrivate', 'twoWaySum', 'twoWayFiles'];

    // ---- identity (set in .env) ----

    /** Unique name of this node (.env: cluster.nodeName) */
    public string $nodeName = '';

    /** In $nodes, in place of the address: a node that cannot be reached from outside */
    public const NAT = 'nat';

    /**
     * All nodes: "n1=https://n1.example.com/,n2=...,n3=..." (.env: cluster.nodes).
     * "n4=nat": a node behind a NAT, which opens all the connections itself. It
     * takes part in everything but votes, and is never the primary.
     */
    public string $nodes = '';

    /** Shared by all nodes, at least 32 characters (.env: cluster.clusterKey) */
    public string $clusterKey = '';

    /**
     * This node is stopped (the setup page writes it to .env): it takes no part
     * in the cluster and answers visitors with 503. To the others it is a node
     * that is down; when it is started it catches up like one.
     */
    public bool $stopped = false;

    // ---- what is replicated ----

    /**
     * The whole database is replicated; nothing has to be listed. Named here
     * are only tables that must stay on their node, besides those the cluster
     * already leaves out: its own, the queue, the migrations list, Shield's
     * login attempts and database sessions.
     *
     * @var list<string>
     */
    public array $localTables = [];

    /**
     * How changes are noticed. "triggers": by the database, whatever writes.
     * "queries": in PHP, for writes made through CodeIgniter; for database
     * users that may not create triggers. "auto": triggers if the database
     * allows them, queries otherwise.
     */
    public string $capture = 'auto';

    /**
     * With "queries": every so many seconds all tables are compared, which
     * also finds what other programs wrote. 0 = never.
     */
    public int $captureSweep = 3600;

    /** The structure of the database is looked at before logging, at most once in so many seconds (0 = at every write) */
    public int $structureCheck = 5;

    /**
     * HTTP status of a request whose writes were saved on the primary but not
     * confirmed by a majority. 503 replaces the page; any other status keeps
     * the page of the application. The response always carries the header
     * "X-Cluster-Unconfirmed: 1".
     */
    public int $unconfirmedStatus = 503;

    /**
     * An update that changes only these columns stays on its node until the
     * row changes for another reason (avoids a replicated write per request);
     * such an update is allowed on replicas too.
     *
     * @var list<string>
     */
    public array $volatileColumns = ['last_active', 'last_used_at', 'updated_at'];

    /** The replicated database: a group of Config\Database; empty = the default one */
    public string $dbGroup = '';

    /**
     * A former primary that comes back with writes no majority confirmed takes
     * a fresh copy by itself; its old log is saved in writable/cluster/ first.
     * Other differences always wait for the administrator.
     */
    public bool $autoResync = true;

    // ---- gateway (can also be changed at runtime with setting()) ----

    /**
     * GET patterns that any node may answer itself, e.g. ['/', 'products*'].
     * Everything else goes to the primary. Do not list pages with forms.
     *
     * @var list<string>
     */
    public array $localPaths = [];

    /** Share the localPaths requests among all nodes (when DNS points to only one) */
    public bool $spread = false;

    /** Requests of one node waiting for the primary at once. Keep well below the PHP worker limit. */
    public int $maxForwards = 4;

    /** How long a request waits for such a place before answering 503, seconds */
    public float $forwardWait = 3;

    /** A request with one of these cookies always goes to the primary */
    public array $stickyCookies = ['ci_session', 'remember'];

    /**
     * After a write, the visitor's reads go to the primary for this long
     * (a cookie), so that they see what they just saved. 0 = off.
     */
    public int $stickySeconds = 10;

    // ---- files (files, filePaths, fileExclude and fileNewerThan can also be changed at runtime with setting()) ----

    /**
     * Keep the files of the application the same on all nodes: the primary is
     * the source, the replicas follow it. A node's .env and the cluster's own
     * folder are never touched.
     */
    public bool $files = false;

    /** Folders and files to keep the same, relative to the application folder */
    public array $filePaths = ['app', 'public', 'vendor', 'writable', 'spark', 'composer.json', 'composer.lock'];

    /**
     * Left alone on every node. A pattern without "/" is tried on every name
     * of a path (".git", "*.tmp"); one with "/" is a path ("writable/logs").
     */
    public array $fileExclude = ['.git', 'writable/cache', 'writable/logs', 'writable/debugbar'];

    /**
     * Only files changed lately (by modification date): "1m", "3m", "6m" (months)
     * or "1y". "" = all. Older files are left as they are on every node: they are
     * not copied, replaced or removed.
     */
    public string $fileNewerThan = '';

    /** Bytes of file content per request */
    public int $fileChunk = 524288;

    /** Days a replaced or removed file is kept in writable/cluster/trash; 0 = not kept */
    public int $fileTrashDays = 7;

    // ---- balancing visitors between the nodes ----

    /**
     * Send each visitor to the node that answers them fastest, and away from a
     * node that is busy or unhealthy. Visitors then see the address of a node
     * (n2.example.com) instead of the common one.
     */
    public bool $balance = false;

    /** Seconds a browser is not sent to the start page again */
    public int $balanceRecheck = 300;

    /** Above this average response time (ms) the node looks for a less busy one */
    public int $balanceBusyMs = 800;

    /** The other node must be this much better: 0.6 = at most 60% of our time */
    public float $balanceGain = 0.6;

    /** Seconds the measurements of the other nodes are reused */
    public int $balancePeerTtl = 15;

    /**
     * True only if session cookies are valid on all nodes (Config\Cookie::$domain
     * = '.example.com'). While false, logged-in visitors are never moved.
     */
    public bool $balanceSharedCookies = false;

    // ---- consensus (must be identical on all nodes) ----

    /** Elect a new primary by majority when the current one is silent (3+ nodes) */
    public bool $autoFailover = true;

    /** A write succeeds only after a majority has it (3+ nodes) */
    public bool $syncWrites = true;

    /** A replica silent this long asks the primary for a heartbeat */
    public int $heartbeatSeconds = 45;

    /** The primary stops writing after this long without a majority */
    public int $leaseSeconds = 90;

    /** A replica may start an election after this long. Must exceed leaseSeconds. */
    public int $electionTimeout = 150;

    public int $electionJitterMs = 3000;

    /** Maximum clock difference between nodes, in seconds */
    public int $clockSkew = 300;

    // ---- transport and housekeeping ----

    public string $queue = 'cluster';

    /** Log entries per request */
    public int $batchSize = 200;

    /** ...and at most about this many bytes (hosting limits on request size) */
    public int $batchBytes = 524288;

    /** Compress what nodes send each other */
    public bool $compress = true;

    public int $timeout        = 10;
    public int $connectTimeout = 3;

    /** How long a write may wait for the previous one, seconds */
    public int $lockWait = 10;

    /** Minimum time between two ticks of the same node */
    public int $tickInterval = 15;

    /** Also tick after ordinary requests (PHP-FPM or LiteSpeed only) */
    public bool $tickOnRequests = true;

    /**
     * How many log entries to keep. A replica that needs older ones receives a
     * full copy instead. 0 = keep all.
     */
    public int $logKeep = 10000;

    /** Bytes of a full copy sent per request */
    public int $snapshotChunk = 262144;

    /** Rows of a full copy loaded per transaction */
    public int $loadRows = 500;

    /** Longest time a forwarded request may take, seconds */
    public int $forwardTimeout = 60;

    // ---- a node behind a NAT ----

    /** Longest time it keeps a request open to another node, seconds (hosting may cut longer ones) */
    public int $natWait = 25;

    /** How long one tick of it keeps the connections open: until about the next one, seconds */
    public int $natRun = 57;

    /**
     * Only on that node (its .env): tables it does not follow. Their rows are not
     * even sent to it; the tables are there, with whatever this node puts in them.
     *
     * @var list<string>
     */
    public array $natExcludeTables = [];

    /**
     * The other way round: the only tables this node follows. Ignored when
     * $natExcludeTables is set.
     */
    public array $natIncludeTables = [];

    /**
     * Only on that node (its .env): subfolders of writable/ it does not follow,
     * e.g. "orders,uploads/tmp". What it has in them is left alone.
     *
     * @var list<string>
     */
    public array $natExcludeWritable = [];

    /**
     * The only folders of writable this node follows; what is outside writable is
     * not affected. Ignored when $natExcludeWritable is set.
     */
    public array $natIncludeWritable = [];

    /**
     * Tables the node behind the NAT writes too, synchronised both ways, each
     * with the columns that pair its rows: "customers:code",
     * "products:barcode+customer". With any, the node follows only what
     * natIncludeTables names, keeps its own code, serves its own visitors.
     */
    public array $twoWayTables = [];

    /** Columns that never leave that node, "table.column" with "*" */
    public array $twoWayPrivate = ['*.pwd*', '*.password*', '*.api_key*', '*.iban'];

    /** Columns where changes made on both sides are added up, e.g. "products.quantity" */
    public array $twoWaySum = [];

    /**
     * On a node behind a NAT: folders under writable ("orders") that it writes
     * too. Their files go both ways, with the rules of twoWayTables; the primary
     * must synchronise them (files, filePaths). twoWayWrite gates what comes in.
     */
    public array $twoWayFiles = [];

    /** Write what comes from the cluster in that node's database. Off: only send */
    public bool $twoWayWrite = false;

    // ---- queue and tasks ----

    /** Cron expression of the periodic cluster work and of the queue worker */
    public string $cycleCron = '* * * * *';

    /** Daily comparison of the data of all nodes */
    public string $verifyAt = '4:30 am';

    /** A failed one-off job (seed, resync) runs again after this many seconds */
    public int $jobRetryDelay = 60;

    /** ... at most this many times */
    public int $jobMaxAttempts = 60;

    /**
     * Seconds a job, and the worker started by a tick, may work before
     * stopping; long jobs go on in the next run. Keep it well under the
     * time limit of PHP on the hosting.
     */
    public int $jobBudget = 15;

    /** A job whose worker died is queued again after this many seconds */
    public int $jobStuckAfter = 300;

    // ---- access ----

    /** The cluster/control page */
    public bool $controlEnabled = true;

    /** Accept the cluster key on the control page. Turn off once an administrator exists. */
    public bool $controlByKey = true;

    /** Secret of the tick URL; empty = derived from clusterKey */
    public string $tickToken = '';

    /** Wrong keys accepted per minute and address before slowing down */
    public int $maxKeyAttempts = 5;

    /** Used by "Create the administrator" when the form is left empty */
    public string $adminUsername = 'admin';

    public string $adminEmail = '';

    /** Remove it from .env after the account exists */
    public string $adminPassword = '';

    /** Views of the package; override to use your own */
    public array $views = ['control' => '\CI4Cluster\Views\control', 'balance' => '\CI4Cluster\Views\balance'];

    public function __construct()
    {
        parent::__construct();

        // BaseConfig only overrides array keys that already exist
        foreach (self::LISTS as $name) {
            $value = env("cluster.{$name}") ?? env("cluster_{$name}");

            if (is_string($value)) {
                $this->{$name} = array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn (string $v): bool => $v !== ''));
            }
        }
    }

    public function tickToken(): string
    {
        if ($this->tickToken !== '') {
            return $this->tickToken;
        }

        return strlen($this->clusterKey) < 32 ? '' : substr(hash_hmac('sha256', 'tick', $this->clusterKey), 0, 32);
    }
}
