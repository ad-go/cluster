# Configuration

Every setting can be given in `.env` (`cluster.name`) or in `app/Config/Cluster.php`.
Lists are written in `.env` separated by commas. `.env` wins.

!!! note "Exception"
    `localPaths`, `spread`, `maxForwards`, `files`, `filePaths` and `fileExclude` saved with `setting()` win, cluster wide.
    See [Runtime settings](../customization/runtime_settings.md).

Timings must be identical on all nodes, with `electionTimeout > leaseSeconds`.


## Identity

| Setting | Default | Description |
|---|---|---|
| `nodeName` | `''` | Unique name of this node |
| `nodes` | `''` | All nodes: `n1=https://…/,n2=…,n3=…` |
| `clusterKey` | `''` | The shared secret, at least 32 characters |
| `stopped` | `false` | The node is stopped: it takes no part in the cluster and answers with 503 ([details](../quick_start_guide/browser_setup.md)) |

## What is replicated

| Setting | Default | Description |
|---|---|---|
| `localTables` | `[]` | Tables that stay on their node, besides those already left out; the rest of the database is replicated |
| `capture` | `'auto'` | How changes are noticed: `auto`, `triggers` or `queries` (without triggers, in PHP) |
| `captureSweep` | `3600` | With `queries`: every how many seconds all tables are compared; 0 = never |
| `structureCheck` | `5` | The structure is looked at before logging at most once in so many seconds; 0 = at every write |
| `unconfirmedStatus` | `503` | HTTP status of a request saved on the primary but not confirmed by a majority; 503 replaces the page |
| `volatileColumns` | `['last_active', 'last_used_at', 'updated_at']` | An update of only these columns is not replicated by itself and is allowed on replicas too |
| `dbGroup` | `''` | The replicated database: a group of `Config\Database`; empty = the default one |
| `autoResync` | `true` | A former primary with unconfirmed writes takes a full copy by itself |

## Gateway

| Setting | Default | Description |
|---|---|---|
| `localPaths` | `[]` | GET patterns any node may serve (no pages with forms) |
| `spread` | `false` | Spread local requests over the nodes (when DNS points at one) |
| `maxForwards` | `4` | How many requests may wait for the primary at once |
| `forwardWait` | `3` | How long a request waits for a slot, then 503 (seconds) |
| `stickyCookies` | `['ci_session', 'remember']` | A request with one of these cookies goes to the primary |
| `stickySeconds` | `10` | After a write, the visitor reads from the primary for this long; 0 = off |

## Files

| Setting | Default | Description |
|---|---|---|
| `files` | `false` | Keep the application files the same on all nodes; the primary is the source |
| `filePaths` | `['app', 'public', 'vendor', 'writable', 'spark', 'composer.json', 'composer.lock']` | Folders and files kept the same, relative to the application folder |
| `fileExclude` | `['.git', 'writable/cache', 'writable/logs', 'writable/debugbar']` | Left alone on every node; a pattern without `/` is tried on any name of a path |
| `fileChunk` | `524288` | Bytes of file content per request |
| `fileNewerThan` | `''` | Only recently changed files: `1m`, `3m`, `6m`, `1y`; empty = all |
| `fileTrashDays` | `7` | Days a replaced or removed file stays in the trash; 0 = not kept |

## Balancing visitors

| Setting | Default | Description |
|---|---|---|
| `balance` | `false` | Send every visitor to the node that answers them fastest |
| `balanceRecheck` | `300` | Seconds a browser is not sent to the start page again |
| `balanceBusyMs` | `800` | Above this average response time (ms) the node looks for a less busy one |
| `balanceGain` | `0.6` | How much better the other must be: 0.6 = at most 60% of our time |
| `balancePeerTtl` | `15` | Seconds the measurements of the other nodes are reused |
| `balanceSharedCookies` | `false` | The session is valid on all nodes: logged-in visitors may be moved too |

## Consensus

| Setting | Default | Description |
|---|---|---|
| `autoFailover` | `true` | Elect another primary when the current one is silent (3+ nodes) |
| `syncWrites` | `true` | A write succeeds only with a majority |
| `heartbeatSeconds` | `45` | Silence after which a replica asks for a heartbeat |
| `leaseSeconds` | `90` | How long the primary keeps writing without a majority |
| `electionTimeout` | `150` | Silence after which an election starts |
| `electionJitterMs` | `3000` | Random delay before an election (ms) |
| `clockSkew` | `300` | Largest clock difference between nodes (seconds) |

## Transport and housekeeping

| Setting | Default | Description |
|---|---|---|
| `queue` | `'cluster'` | Name of the queue |
| `batchSize` | `200` | Log entries per request, at most |
| `batchBytes` | `524288` | …and at most about this many bytes |
| `compress` | `true` | Compress what nodes send each other |
| `timeout` | `10` | Timeout between nodes (seconds) |
| `connectTimeout` | `3` | Connection timeout (seconds) |
| `lockWait` | `10` | How long a write waits for the previous one (seconds) |
| `tickInterval` | `15` | Minimum time between two ticks of a node (seconds) |
| `tickOnRequests` | `true` | Also tick after ordinary requests (PHP-FPM or LiteSpeed only) |
| `logKeep` | `10000` | Entries kept in the log; 0 = all |
| `snapshotChunk` | `262144` | Bytes per piece when downloading a full copy |
| `loadRows` | `500` | Rows of a copy loaded per transaction |
| `forwardTimeout` | `60` | Longest a request forwarded to the primary may take (seconds) |
| `natWait` | `25` | How long a [node behind a NAT](../guides/nat.md) keeps a request open (seconds) |
| `natRun` | `57` | How long one tick of it keeps the connections (seconds) |
| `natExcludeTables` | `[]` | Only in its `.env`: tables it does not follow |
| `natIncludeTables` | `[]` | Only these tables; ignored when `natExcludeTables` is set |
| `natExcludeWritable` | `[]` | Only in its `.env`: subfolders of `writable` it does not follow |
| `natIncludeWritable` | `[]` | Only these folders of `writable`; ignored when `natExcludeWritable` is set |

## Queue and Tasks

| Setting | Default | Description |
|---|---|---|
| `cycleCron` | `'* * * * *'` | Cron expression of the cycle and the worker |
| `verifyAt` | `'4:30 am'` | Time of the daily data verification |
| `jobRetryDelay` | `60` | Seconds before a failed one-off job is tried again |
| `jobMaxAttempts` | `60` | How many times at most |
| `jobBudget` | `15` | How long a job, or the worker of a tick, works (seconds); well under the hosting's PHP limit |
| `jobStuckAfter` | `300` | Seconds before a job whose worker died is queued again |

## Access

| Setting | Default | Description |
|---|---|---|
| `controlEnabled` | `true` | The `cluster/control` page is on |
| `controlByKey` | `true` | The page accepts the cluster key; turn off once the administrator exists |
| `tickToken` | `''` | Secret of the tick URL; empty = derived from the key |
| `maxKeyAttempts` | `5` | Wrong keys per minute before 429 |
| `adminUsername` | `'admin'` | Username of the administrator created from the page |
| `adminEmail` | `''` | Default email for the administrator |
| `adminPassword` | `''` | Default password; remove it after use |
| `views` | `…` | Views of the package: `control`, `balance` |
