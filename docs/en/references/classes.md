# Classes and methods

## `service('cluster')` / `cluster()`

| Method | Description |
|---|---|
| `write(callable $work): mixed` | transaction confirmed by a majority; on the primary only |
| `flush(float $seconds = 5.0, bool $confirm = true): bool` | logs the noted changes and delivers them; runs by itself at the end of a request |
| `holdsLease(): bool` | may the primary still write? |
| `isPrimary(): bool` | is this node the primary? |
| `healthy(): bool` | can it do its part right now? (the `cluster/health` route) |
| `state(): array` | role, primary, epoch, `head`, `sync` |
| `readiness(): string` | `fresh`, `stale` or `broken` |
| `status(): array` | state of the node and its peers |
| `nodes(): array` | name => URL |
| `tables(): array` | the replicated tables, read from the database, parents first |
| `beat(): bool` | a heartbeat to everyone, now |
| `seed(?array $tables = null): void` | notes existing rows as changed (all tables or the given ones) |
| `queue(string $job, array $data = [], int $delay = 0, bool $once = false): void` | queues a job on the cluster's queue |
| `tick(array $only = […]): bool` | runs the tasks from the web, rate limited |

```php
$status = service('cluster')->status();
```

## Other components

| Class | Role |
|---|---|
| `Libraries\Replication` | sending (in parallel) and applying the log |
| `Libraries\Election` | voting and promotion |
| `Libraries\Proxy` | the gateway |
| `Libraries\Balancer` | visitor balancing |
| `Libraries\Files` | file synchronisation |
| `Libraries\Snapshot` | the full copy |
| `Libraries\Verifier` | checksums |
| `Libraries\Connector`, `Mailbox` | the link to a node behind a NAT |
| `Libraries\Endpoint` | what a node answers to another node |
| `Libraries\Installer` | installation without a command line |
| `setup/cluster-setup.php` | setup, adding nodes and monitoring from the browser |
| `Libraries\Capture` | replicated tables, triggers, notes, structure (`schema()`, `install()`, `remove()`, `local()`) |
| `Authentication\NodeAuthenticator` | Shield authenticator for nodes and the tick |
