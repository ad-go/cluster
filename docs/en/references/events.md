# Events and exceptions

## Events

| Event | When | Parameter |
|---|---|---|
| `cluster.promoted` | the node became primary | the epoch |
| `cluster.diverged` | the node found that its history is not the primary's | `true` if it repairs itself |
| `cluster.quorumLost` | a write had no majority | `true` if it was saved locally |
| `cluster.filesSynced` | a replica finished bringing its files up to date | how many taken, how many removed |

```php
// app/Config/Events.php
Events::on('cluster.promoted', static function (int $epoch): void {
    log_message('critical', 'New primary, epoch ' . $epoch);
});
```

`cluster.quorumLost` fires for every failed write: rate-limit your notifications.

## Exceptions

All extend `CI4Cluster\Exceptions\ClusterException`.

| Exception | When |
|---|---|
| `NotPrimaryException` | a write on a replica; `$primaryName` says where to go |
| `QuorumException` | no majority (HTTP 503); `$saved` = saved locally, not confirmed |
| `SnapshotNeededException` | the log no longer reaches; handled internally by a full copy |

```php
try {
    model('ProductModel')->insert($data);
} catch (\CI4Cluster\Exceptions\QuorumException $e) {
    // if $e->saved is true, do not blindly repeat the operation
}
```
