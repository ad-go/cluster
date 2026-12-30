# Evenimente și excepții

## Evenimente

| Eveniment | Când | Parametru |
|---|---|---|
| `cluster.promoted` | nodul a devenit primar | epoca |
| `cluster.diverged` | nodul a constatat că istoria lui nu e a primarului | `true` dacă se repară singur |
| `cluster.quorumLost` | o scriere nu a avut majoritate | `true` dacă a fost salvată local |
| `cluster.filesSynced` | o replică a terminat de adus fișierele la zi | câte a luat, câte a scos |

```php
// app/Config/Events.php
Events::on('cluster.promoted', static function (int $epoch): void {
    log_message('critical', 'Nod nou primar, epoca ' . $epoch);
});
```

`cluster.quorumLost` se declanșează la fiecare scriere eșuată: limitați notificările.

## Excepții

Toate extind `CI4Cluster\Exceptions\ClusterException`.

| Excepție | Când |
|---|---|
| `NotPrimaryException` | scriere pe o replică; `$primaryName` spune unde |
| `QuorumException` | fără majoritate (HTTP 503); `$saved` = salvat local, neconfirmat |
| `SnapshotNeededException` | jurnalul nu mai ajunge; tratată intern prin copie completă |

```php
try {
    model('ProductModel')->insert($data);
} catch (\CI4Cluster\Exceptions\QuorumException $e) {
    // dacă $e->saved este true, nu repetați orbește operația
}
```
