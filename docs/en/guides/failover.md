# Failover

## Automatic

A primary without a majority for `leaseSeconds` (90 s) stops writing. After
`electionTimeout` (150 s) of silence a replica asks for votes; whoever gets a majority
becomes primary, with a new epoch. With one tick per minute, writes are interrupted for
about 3–5 minutes. Users log in again (or automatically, with remember-me).

It needs at least 3 nodes and `cluster.autoFailover = true`.

## Manual

From the control page (**Make this node primary**), through the API
(`POST cluster/api/promote`) or with `php spark cluster:promote`. Promotion is refused if
the node is diverged or being copied, if a peer is ahead, or if the primary answers.
Otherwise the node asks for votes, as in an automatic election: two simultaneous
promotions cannot produce two primaries.

The page `cluster-setup.php` also moves the role while the primary answers (**Make primary**,
**Stop**): the primary sends its whole log, then votes for the replica.

`--force` skips the checks and the vote and **may lose data**: the other nodes will align
themselves to this one. With two nodes there is nobody to vote with, so manual promotion
is direct.

## The former primary

When it comes back it becomes a replica. If it had writes the majority never confirmed
(the client got a 503 at the time), it takes a full copy from the new primary by itself.
Its old log stays in `writable/cluster/discarded-*.jsonl`. Turn this off with
`cluster.autoResync = false`.

## A hung node

Writes do not wait for nodes beyond the majority, so a node that does not answer does not
slow them down. If two nodes out of three do not answer, writes return 503.
