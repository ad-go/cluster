# Replicating data

The **whole database** declared in `.env` (`database.default.*`) is replicated, except the
tables that belong to one node. No tables are declared and nothing is added to the models.

## How it works

The cluster notices changes in one of two ways, chosen at installation (`capture`):

| | `triggers` | `queries` |
|---|---|---|
| When | the database allows creating triggers | the database user lacks the `TRIGGER` privilege |
| Who notices | the database | PHP, at every write query made through CodeIgniter |
| Writes of other programs | noticed at once | found by the periodic comparison (`captureSweep`, one hour by default) |
| A direct write on a replica | refused by the database | not stopped; the daily verification finds it |
| Cost | one note per changed row | insert with a new id, update and delete by primary key: only the rows touched; otherwise the whole written table is compared |

With `capture = auto` (the default) triggers are tried and, if the database refuses them,
the cluster switches to `queries` by itself. Once the user has the privilege, **Install / update** in
`cluster/control` goes back to triggers. The node's status shows which one is in use.

### With triggers

1. At installation every replicated table gets three triggers (insert, update, delete).
2. On the primary the trigger notes the changed row in `cluster_changes`, in the same
   transaction as the write. A write that is rolled back leaves nothing.
3. At the end of the request the notes become log entries: each row as it is at that
   moment. The log reaches the replicas before the response goes out.
4. On a replica the trigger **refuses** the write. Only the cluster may change replicated
   tables there, while it applies what the primary sent.

### Without triggers

1. At installation a fingerprint of every replicated row is kept in `cluster_rows`.
2. Every write query that goes through CodeIgniter (model, Query Builder, `query()`) marks
   its table; for `UPDATE` and `DELETE`, also the tables linked by foreign keys.
3. At the end of the request the rows whose key shows in the query are checked directly,
   and the other marked tables are compared with the fingerprints. New,
   changed and missing rows become log entries and reach the replicas before the response.

!!! note
    A write with a condition other than the primary key reads the whole table. On tables
    of hundreds of thousands of rows such writes become visibly slower.

The writes of a `spark` command go to the replicas when the command ends. Those of other
programs arrive at the next cycle.

## What stays on each node

| Tables | Why |
|---|---|
| `cluster_*` | the node's state and log |
| `queue_jobs`, `queue_jobs_failed` | every node has its own jobs |
| `migrations` | the migrations run on the node |
| `auth_logins`, `auth_token_logins` | Shield notes login attempts where they happen |
| the session table, with database sessions | every request writes it |
| those in `localTables` | your choice, in `app/Config/Cluster.php` |

Everything else is replicated, including the Shield accounts (users, identities, groups,
permissions, remember-me) and the Settings table.

Primary keys of several columns are supported. A table **without a primary key** is
replicated too: its rows are told apart by their content, and the log says how many rows
with a given content there must be. For such a table every write costs a read of the whole
table, so a primary key remains preferable on large tables.

## Structure

The structure follows the primary, through the log, in order with the data:

- **a new table**: replicas create it, with indexes and foreign keys, then receive its rows;
- **added columns**: replicas add the same columns; no row is sent again;
- **another change** (another type, a dropped column) or a table **dropped and created
  again**: replicas make it anew from the primary's definition and receive all its rows again;
- **a dropped table**: it disappears from the replicas too.

Run migrations on the primary only. The cluster notices the change at the next write or,
at the latest, at the next cycle.

!!! note
    When a table is made anew its rows are sent again. Until all have arrived, a replica
    has an incomplete table.

## Volatile columns

An update that changes only columns in `volatileColumns` (by default `last_active`,
`last_used_at`, `updated_at`) is not replicated by itself and is allowed on replicas too.
This way an API token used on a replica does not cause a cluster-wide write.

## Writes that must not be lost

```php
cluster()->write(static function () use ($id) {
    db_connect()->table('orders')->where('id', $id)->update(['paid' => 1]);
});
```

`write()` is a transaction that returns only after a majority has the data, and throws
otherwise:

- `NotPrimaryException`: the node is not the primary;
- `QuorumException` (HTTP 503): no majority. `$e->saved = true` means saved locally but
  not confirmed; do not blindly repeat the operation.

Outside `write()`, a request whose writes were saved on the primary but could not be
confirmed by a majority gets the header `X-Cluster-Unconfirmed: 1` and the status in
`unconfirmedStatus`. With 503 (the default) the page is replaced; with another status,
202 for example, the application's page stays and the application decides what to show.

## Existing data

If the primary had data before installation, press **Record existing data** (or
`php spark cluster:queue seed`). The rows are noted and sent in portions.

!!! warning
    With triggers, `TRUNCATE` is not replicated: use `DELETE`.
