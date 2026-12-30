# Setup from the browser

`cluster-setup.php` is a single file that installs the first node, then adds the next
ones, one at a time, and shows the state of them all. `php spark cluster:setup` puts it
in `public/`; it is also in `vendor/ci4-cluster/cluster/setup/`.

!!! warning
    The script has only been tried locally, with PHP's built-in server and a test FTP server.

## The first node

1. Prepare the application on your computer (see [Installation](../getting_started/install.md),
   step 2) and upload it by FTP to the first hosting.
2. Open `https://n1.example.com/cluster-setup.php`.
3. Fill in the form:

| Field | What goes in |
|---|---|
| Name, address of the node | `n1` and its public address; it is also the node's `app.baseURL` |
| Cluster key | proposed by the script; keep it, it is the password of the page |
| Installation code | the content of `writable/cluster-setup-code.txt`, read by FTP |
| Database | the database created in the hosting panel |

The installation code proves you have access to the files: without it, whoever reached the
page first could install. The file disappears after installation.

If "Address of the node" is another server than the one the script runs on, the FTP
account appears too: the script then copies the application there. This lets you start the
script on your own computer (`php -S localhost:8080 -t public`) without uploading the files by hand.

## Adding a node

On the new hosting you need: the node's address pointing at the application's `public`
folder, an empty database and an FTP account. Then, on the page of any installed node:

1. fill in the name (`n2`), address, database and FTP account of the new node;
2. press **Copy and install**.

The script:

1. checks the FTP account and that the given folder is the one the node's address serves
   (it uploads a file and asks for it back over HTTP);
2. copies the application, in portions, with a progress bar; if it stops, press again and
   it goes on where it stopped;
3. writes the new node's `.env` and installs it;
4. tells the other nodes.

The new node starts empty and receives a full copy of the data from the primary. The
script is copied too, so the next node can be added from any of them.

Nodes are added one at a time, and only while all existing ones answer and have the same
list of nodes.

A server that cannot be reached from the internet joins from its own page: see
[A node behind a NAT](../guides/nat.md).

## Monitoring

After installation the page shows, for every node, its role, sync state, position in the
log, health, queue and last tick, and warns when there is not exactly one primary or when
the lists of nodes differ.

While the page is open it also runs the periodic work of the nodes, so a new node catches
up without a cron. For normal operation you still need the tick every minute; the
addresses are shown on the page.

## Stopping and starting a node

**Stop** takes a node out of work without taking it out of the cluster, for maintenance for example:

- the node receives no data, does not vote, and answers visitors with 503. The setting is
  `cluster.stopped = true` in its `.env`. The administration page keeps working on it;
- if it is the primary, an up-to-date replica takes over first, with no write lost;
- it is refused if the remaining nodes, running and up to date, are no longer a majority. Out of
  three nodes one can be stopped; while it is, another one failing blocks the writes.

**Start** brings it back: it takes what it missed from the log or, after a long stop, a full copy.

**Make primary** moves the primary role to an up-to-date replica, with the current primary's agreement.

## Editing a node

**Edit** changes the address and the database. The name stays: the other nodes know it by it.

- The new **address** must already lead to this node, with the script reachable there. It is then
  written on all nodes and in the node's `app.baseURL`.
- The **database** is first tried from that node. Accepted: the same database (another server name,
  user or password), an old database of this node, or an empty one, which receives a full copy.
  The database of another node or application is refused. The old database is not deleted.
- The password is not shown; left empty, it stays as it is.
- The primary cannot move to another database: make another node the primary first.
- A node whose database does not answer is shown with its error and can be repaired here too.

## Removing a node

The **Remove** button next to a node takes it out of the cluster, from the page of any node:

- the others drop it from their list (`cluster.nodes` in `.env`);
- the node taken out receives no more data. It keeps its files and database, without triggers,
  and becomes an application of its own: stop it or change its address, otherwise its visitors
  write data the cluster does not see;
- a node that is down can be removed too. If it starts again, the others refuse its requests;
- the primary cannot be removed: make another node the primary first.

To bring it back, add it again with the form. Its data is replaced by the cluster's.

## Security

- After installation the page asks for the cluster key; after 5 wrong keys it refuses for a few minutes.
- FTP passwords are used only for copying and are not stored. The database password ends
  up in the `.env` of its node.
- Use HTTPS. If you no longer need the page, delete the file from `public/`.

## Limits

- The public folder must be directly inside the application folder (the standard layout).
- The code is copied, not the data in `writable/` (sessions, uploaded files, logs).
  With [file synchronisation](../guides/files.md) on, they then reach the new node by themselves.
- Thousands of files over FTP take a few minutes on an ordinary connection.

## Verification

Below the monitoring, the **Check now** button (the same: the button in `cluster/control`
and `php spark cluster:check`) shows, for every node and for the cluster:

| What | How |
|---|---|
| every node | PHP and extensions, the database, InnoDB tables, locking the state row, triggers or noticing in PHP, writing to `writable` and `.env`, the last tick, HTTP requests to the other nodes |
| the same on all | PHP and database version, `sql_mode`, time zone, the fingerprint of a test row, the tables, the clock |
| a test write | the primary creates the table `cluster_selftest`, writes a row, asks every replica whether it has them, then drops the table and asks again |

`✓` is fine, `✗` must be fixed, `!` works but deserves a look (noticing without triggers,
for example). Run the verification after installing each node.
