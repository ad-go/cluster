# Concepts

## Nodes and roles

Every hosting account is a **node**: the same application and its own database.

| Role | What it does |
|---|---|
| `primary` | the only writer; sends changes to the others |
| `replica` | receives changes; passes writes on to the primary |
| `none` | not installed yet |

```
            www.example.com
          /        |        \
   n1 (primary) n2 (replica)  n3 (replica)
      │  ────── changes ─────►  │
```

## Gateway

A filter that runs before the application decides where a request is executed:

- anonymous reads matching `localPaths` are served by the node that received them;
- everything else (writes, requests with a session or an `Authorization` header) goes to the primary;
- after a write, the visitor reads from the primary for a few seconds (`stickySeconds`),
  so that they see what they just saved.

## The log and the epoch

Every change gets a consecutive number (`head`) and the **epoch** of the primary that
made it. The epoch grows with every change of primary and has a single owner: a node
becomes primary only with the votes of a majority. Every entry also carries a hash
chained to the previous one, so two different histories cannot be mistaken for each other.

## Majority and lease

A write succeeds once at least two nodes out of three have it; the third is not waited
for. A primary that lost its majority stops writing after `leaseSeconds`, before a
replica may start an election (`electionTimeout`).

!!! note
    With two nodes there is neither automatic failover nor majority confirmation.

## Jobs and the tick

Everything that can fail (sending changes, elections, the full copy) runs as a Queue
job, started periodically by Tasks. Without a local cron, the cycle is driven by a
"tick" URL. Long jobs work for `jobBudget` seconds and go on at the next run.
