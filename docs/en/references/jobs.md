# Jobs and Tasks

The `cluster-cycle` task queues, and `queue:work cluster` runs:

| Job | Where | On failure |
|---|---|---|
| `cluster-sync` | primary: heartbeat and missing data, in parallel; replica: watching the primary, elections and asking for the copy it needs. Also prunes the log | run again at the next cycle |
| `cluster-files` | primary: reads new files; replica: takes what differs, in portions (only with `files = true`) | run again at the next cycle |
| `cluster-verify` | primary, daily | the next day |
| `cluster-resync` | replica: full copy, in portions | queued again until it succeeds (`jobMaxAttempts`) |
| `cluster-seed` | primary: existing data, in portions | the same |

A write is confirmed on the spot, inside the request, and stops at the majority.

## Portions and interruptions

- A job works for `jobBudget` seconds, then queues itself to go on. The worker started by
  a tick stops after the same time.
- Queue does not pick up a job again when its worker died (time limit, restart). The cycle
  finds such jobs after `jobStuckAfter` seconds and queues them again.

## Scheduled tasks

`cluster:setup` adds the call `\CI4Cluster\Cluster::schedule($schedule);` to `Config/Tasks.php`.

| Task | When |
|---|---|
| `cluster-cycle` | `cycleCron` |
| `cluster-worker` (`queue:work cluster -stop-when-empty -max-time jobBudget`) | `cycleCron` |
| `cluster-verify` (`cluster:queue verify`) | daily at `verifyAt` |
