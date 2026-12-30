# Consistency and repair

## State of a replica (`sync=`)

| State | Meaning | Reads matching `localPaths` |
|---|---|---|
| `ok` | up to date and heard from within `leaseSeconds` | answered here |
| `behind` | entries are missing | from the primary |
| `copy` | needs a full copy; asks for it by itself | from the primary |
| `loading` | its tables are being replaced | from the primary; 503 without one |
| `broken` | its data is not the cluster's; waits for the administrator | from the primary; 503 without one |

Without a primary, a replica that is `ok`, `behind` or `copy` answers with what it has,
which may be old. A `broken` or `loading` node is no candidate in elections.

## Divergence

Every log entry carries a hash chained to the previous one, so a replica notices at once
when its history is not the primary's. What follows depends on the cause:

| Cause | What happens |
|---|---|
| A former primary with unconfirmed writes (from an older epoch than the primary's) | `copy`: it takes a full copy by itself |
| A former primary with rows written but not logged before it failed | `copy`: an automatic full copy (`broken` with `autoResync = false`) |
| A direct write to a replicated table, on a replica | refused by the trigger |
| A primary restored from a backup (replicas have more, from the same epoch) | `broken`: the administrator decides |
| Data differs although the logs agree (found by verification) | `broken`: the administrator decides |

For `broken`: save the node's database from the hosting panel if it holds data you need,
then press **Resynchronise** on it. The replaced log is kept in
`writable/cluster/discarded-*.jsonl` (the last 5).

!!! danger "A primary restored from a backup"
    The newer data exists only on the replicas, and resynchronising deletes it. Export it
    first. Until the resync, writes return 503.

## Verifying the data

`cluster:queue verify`, daily (`verifyAt`) or from the control page, compares checksums
and also finds rows changed directly in a node's database. A replica that differs from
the majority becomes `broken`. If the **primary** differs from the majority it is only reported.

## Log and full copy

The log keeps the newest `logKeep` entries. A replica further behind, or a reinstalled
node, receives a copy of the tables:

1. the primary writes the copy to a file, a part of it at every request of the replica, reading
   the tables in the order of their primary key, `loadRows` rows at a time;
2. the replica downloads it in pieces of `snapshotChunk` bytes;
3. the replica replaces its tables, `loadRows` rows per transaction.

All steps go on where they stopped if the request ends or the node restarts, and writes
do not wait. What changes during the copy comes afterwards from the log, kept from the
position of the copy for one more hour after its last use, even beyond `logKeep`. If the structure of a table
changes meanwhile, the copy starts again.

Verifying the data holds back writes while it reads one table, one table after another.
