# A node behind a NAT

A server that cannot be reached from the internet (in an office, without a public address) can be a
node of the cluster. It is listed without an address:

```ini
cluster.nodes = "n1=https://n1.example.com/,n2=https://n2.example.com/,n3=https://n3.example.com/,office=nat"
```

It opens all the connections: it keeps one request open to every node with a public address, receives
through it what would have been sent to its own address, and returns the answers the same way. A write
in the cluster usually reaches it in less than a second.

## What it does and does not do

| | |
|---|---|
| receives data, verifies it, takes full copies | like any replica |
| writes made through it | are forwarded to the primary, as from any replica |
| stop, start, edit, remove, check | from the page of any node, while it is connected |
| votes, majority | no; with three public nodes the majority stays 2 of 3, with or without it |
| primary | never |
| visitor balancing | takes no part |

## When its internet is down

- The cluster does not wait for it: writes on the other nodes go on without delay.
- It still answers reads, with the data it has.
- **Writes made through it are refused (503)** until the connection is back.
- Afterwards it takes what it missed from the log or, if the log (`logKeep`) does not reach that far
  back, a full copy. It also learns by itself that the primary or the node list has changed.

## Installation

On the server: the CodeIgniter 4 application, an **empty** database set in `.env`, and `app.baseURL` with its
address on the local network. The node also needs a web server for that address.

### With Composer, from the command line

In the application's `composer.json`:

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/ad-go/cluster" }]
```

```sh
composer require ci4-cluster/cluster:^1.1
php spark shield:setup        # answer "n" to migrating: the database must stay empty
php spark cluster:setup office
php spark cluster:join office https://n1.example.com/     # asks for the cluster key
```

Then every minute (cron or, on Windows, the task scheduler), as the user of the web server:

```sh
php spark cluster:connect
```

`cluster:connect` does the periodic work and keeps the connections for about a minute. The key can also be
given in the `CLUSTER_KEY` environment variable. `--url` sets a local address other than `app.baseURL`.

### From the browser

1. Put the application on the server and open `cluster-setup.php` there.
2. Tick **join an existing cluster**, then fill in the address of a node of the cluster, the cluster
   key, the installation code and the database. The node's address is the one in the local network.
3. Schedule the tick every minute, on the server or another computer in the network:
   `curl -s "http://local-address/cluster/tick?key=…"`. Without it the node is not connected.

After `cluster:setup` the `.env` file already has a key, and the page asks for it instead of showing the
form: on a node prepared with Composer use `cluster:join`.

All public nodes must answer and have the same list. The server must be able to open its own address:
that is how requests from the cluster reach its administration page.

## What it should not follow

In the `.env` of the node behind the NAT (no effect on the other nodes):

```ini
cluster.natExcludeTables = "awb_history,logs"
cluster.natExcludeWritable = "orders,uploads/tmp"
```

Or the other way round, only what is to be synchronised:

```ini
cluster.natIncludeTables = "customers,products"
cluster.natIncludeWritable = "orders"
```

- `natIncludeTables` is ignored when `natExcludeTables` is set; `natIncludeWritable` is ignored
  when `natExcludeWritable` is set. Tables and folders can be chosen independently.
- With `natIncludeTables`, tables created later are not synchronised to the node either.
- With `natIncludeWritable`, of `writable` only the listed folders are synchronised; what is
  outside `writable` (the code) is not affected.
- All nodes need a version of the package that knows `natIncludeTables`; an older one would
  send the node all the rows.

**Tables** (exact names, without the prefix)

- Their rows are not sent to the node, not in a full copy either. Its log only gets the table name and the key of the row.
- The table still exists on the node, empty at first, so that the application works; new columns appear there too.
- Programs on the node may write to it; what they write stays there. Writes from a browser still go to the primary.
- Dropping the table in the cluster does not drop it on the node.
- Taken off the list, the table is followed again: the node takes a full copy by itself, and what only
  it had in the table is lost.
- Do not exclude a table in which the node writes rows tied by a foreign key without `CASCADE` to a
  replicated table: deleting the parent row would be refused there.

**Subfolders of `writable`** (they matter only with [file synchronisation](files.md) on)

- Paths from `writable`, with everything in them; `*` may be used.
- What the node has in them is left alone. Taken off the list, they become the same as on the primary again.

Changes apply from the next tick. **Check now** shows the list and points out tables that do not exist.

## Two-way tables

For an application that must also write on the node behind the NAT, even without a connection.
In the node's `.env`, **before it joins** (otherwise it takes its tables from the cluster):

```ini
cluster.twoWayTables = "customers:code,products:barcode+customer"
cluster.twoWaySum = "products.quantity"
# cluster.twoWayWrite = true
```

After each name come the columns that pair the rows; ids remain each side's own. The node
periodically compares what it has and what the primary has with what both had at the last round:

| Case | Result |
|---|---|
| a field changed on one side | that value |
| changed on both | the node wins, with a warning in the log |
| a `twoWaySum` column changed on both | the differences are added |
| a row removed on one side | removed on the other |
| many removals at once | held until `php spark cluster:twoway --force` |
| a row the primary refuses (its key belongs to another row) | the others go through; it is reported as `refused` and tried again every round until you resolve the clash |

- **First round:** the node is the source; what only the cluster has is removed. A table the cluster lacks is created.
- **`twoWayWrite`** is off by default: the node only sends, and nothing is written in its database.
  `php spark cluster:twoway` shows as `would` what it would write.
- **`twoWayPrivate`** (by default `*.pwd*`, `*.password*`, `*.api_key*`, `*.iban`): columns that
  never leave the node and are not written from the cluster.
- A node with such tables follows only what `natIncludeTables` names (by default nothing), gets no
  code from the primary (only the `natIncludeWritable` folders) and serves its own visitors.
- Installing adds only the tables of the cluster, of its queue and `settings`; the application's and Shield's
  migrations are not run on this node.
- **Join** with `php spark cluster:join`; only then may the node's database be non-empty.
  `natExcludeTables` must be unset, and the `natIncludeTables` tables must not be in it.
- Each table needs a primary key of one column. No triggers on it.
- Every round reads the whole table: fit for thousands of rows, not millions.

## Two-way folders

Files normally come only from the primary. For folders of `writable` that the node behind the NAT writes too:

```ini
# .env of the node
cluster.twoWayFiles = "orders"
cluster.twoWayWrite = true
```

The primary must synchronise those folders (`cluster.files`, `cluster.filePaths`, e.g. `writable/orders`);
from it they reach the replicas. The rules are those of the tables, with one difference: nothing is removed
at the first round, a file that only one side has is copied to the other.

| Case | Result |
|---|---|
| new or changed file on one side | it reaches the other |
| changed on both | the node wins |
| removed on one side | removed on the other |
| many removals at once | held until `php spark cluster:twoway --force` |
| older than `fileNewerThan` | left where it is, not removed |

Without `twoWayWrite` the node sends its files and writes nothing from the cluster. What is replaced or
removed stays `fileTrashDays` days in `writable/cluster/trash`, on both sides. Only `writable` can be
written, and only what the primary synchronises.

Rows of two-way tables are written as by an ordinary application, so its triggers run. Before writing, the
package raises the event `cluster.twoway` (node they come from, connection); `app/Config/Events.php` can use
it, for example to set the user that audit triggers ask for:

```php
Events::on('cluster.twoway', static function (string $node, $db) { $db->query('SET @app_user_id = 1'); });
```

## Settings

| Setting | Default | Description |
|---|---|---|
| `natWait` | `25` | How long a request is kept open (seconds); lower it if the hosting cuts long requests |
| `natExcludeTables` | `[]` | Tables the node does not follow |
| `natIncludeTables` | `[]` | Only these tables; ignored when `natExcludeTables` is set |
| `natExcludeWritable` | `[]` | Subfolders of `writable` it does not follow |
| `natIncludeWritable` | `[]` | Only these folders of `writable`; ignored when `natExcludeWritable` is set |
| `natRun` | `57` | How long one tick keeps the connections (seconds), that is until the next one |

Every public node keeps one PHP process busy while the node is connected; it does not use the database
while waiting.
