# Your first cluster, step by step

The manual way: the same files and the same `.env` uploaded by you to all nodes.
[Setup from the browser](browser_setup.md) does these steps for you.

We assume you followed [Installation](../getting_started/install.md) and uploaded the files.

## 1. Install every node

Open `https://n1.example.com/cluster/control`, enter the `clusterKey` and press
**Install / update**. Repeat on `n2` and `n3`. The first node in `cluster.nodes` becomes
the primary. On MySQL, installation refuses tables that are not InnoDB.

## 2. Start the tick

The page shows a `Tick URL`. Call it every minute **on every node**, from the panel's
cron or from an external service:

```sh
wget -q -O /dev/null --header="Authorization: Bearer <token>" https://n1.example.com/cluster/tick
```

If the service cannot send headers, use `?key=<token>`.

## 3. Check

**Status** on every node must show a single `role=primary`, `sync=ok`, and `ok` for every
peer. `https://n1.example.com/cluster/health` must answer `ok`. Connection errors mean
the hosting blocks requests to the other nodes.

## 4. Create the administrator

On the primary, fill in an email and a password (at least 12 characters), then
**Create the administrator**. Then set on all nodes:

```
cluster.controlByKey = false
```

## 5. Existing data

If the primary already had rows in the replicated tables, press **Record existing data**.
The work is done in portions, over several ticks. Replicas must start without data.

## 6. Try a failover

Stop the primary (or rename `public/index.php`). Within a few minutes another node
becomes primary. See [Failover](../guides/failover.md).
