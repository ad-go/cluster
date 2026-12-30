# Monitoring

## The health route

`GET cluster/health` is public and says only yes or no:

| Response | When |
|---|---|
| `200 ok` | a primary with a majority, or an up-to-date replica |
| `503 unavailable` | a primary without a majority, a replica that is behind or diverged, a node not installed |

Use it for uptime monitors and for DNS health checks.

## Detailed state

- The control page, **Status**: role, `sync`, epoch, position, peers and the queue.
- `GET cluster/api/status` with a token (see [API](api.md)).
- `php spark cluster:status`, where a command line exists.

## Events

For notifications, see [Events and exceptions](../references/events.md):
`cluster.promoted`, `cluster.diverged`, `cluster.quorumLost`.

## Logs

The package's messages start with `cluster:` in `writable/logs/`. Divergence and data
differences are `critical`; passing failures (a node that does not answer, a job run
again) are `warning`.
