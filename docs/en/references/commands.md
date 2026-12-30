# Commands

For local development or hosting with SSH. Without SSH, use the control page.

| Command | What it does |
|---|---|
| `cluster:setup <node>` | prepares the application (after `shield:setup`) |
| `cluster:install` | migrates, configures the peers, sets the role |
| `cluster:join <node> <address>` | on a server behind a [NAT](../guides/nat.md): joins an existing cluster (empty database) |
| `cluster:connect` | on the node behind a NAT, from cron: the periodic work and the connections, about a minute |
| `cluster:status` | state of the node |
| `cluster:queue <sync\|seed\|resync\|verify\|files>` | queues a job: the current cycle, existing data (primary), full copy (replica), comparison (primary), files (`--force`: also the removals held back) |
| `cluster:check` | checks every node, compares them and follows a test write from the primary to the replicas |
| `cluster:promote [--force]` | makes the replica primary, through a vote; `--force` may lose data |
| `cluster:remove <node>` | on the primary: takes a node out of the cluster (also from the control page, field “Node to remove”) |

```sh
php spark cluster:status
php spark tasks:run
```
