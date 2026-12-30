# Clase și metode

## `service('cluster')` / `cluster()`

| Metodă | Descriere |
|---|---|
| `write(callable $work): mixed` | tranzacție confirmată de majoritate; doar pe primar |
| `flush(float $seconds = 5.0, bool $confirm = true): bool` | trece în jurnal schimbările notate și le trimite; rulează singur la sfârșitul cererii |
| `holdsLease(): bool` | primarul mai are voie să scrie? |
| `isPrimary(): bool` | este acest nod primar? |
| `healthy(): bool` | își poate face treaba acum? (ruta `cluster/health`) |
| `state(): array` | rol, primar, epocă, `head`, `sync` |
| `readiness(): string` | `fresh`, `stale` sau `broken` |
| `status(): array` | starea nodului și vecinii |
| `nodes(): array` | nume => URL |
| `tables(): array` | tabelele replicate, citite din bază, părinții întâi |
| `beat(): bool` | heartbeat acum, către toți |
| `seed(?array $tables = null): void` | notează rândurile existente ca schimbate (toate tabelele sau cele date) |
| `queue(string $job, array $data = [], int $delay = 0, bool $once = false): void` | pune un job în coada clusterului |
| `tick(array $only = […]): bool` | rulează taskurile din web, cu limitare de frecvență |

```php
$status = service('cluster')->status();
```

## Alte componente

| Clasă | Rol |
|---|---|
| `Libraries\Replication` | trimiterea (în paralel) și aplicarea jurnalului |
| `Libraries\Election` | vot și promovare |
| `Libraries\Proxy` | gateway |
| `Libraries\Balancer` | balansarea vizitatorilor |
| `Libraries\Files` | sincronizarea fișierelor |
| `Libraries\Snapshot` | copie completă |
| `Libraries\Verifier` | sume de control |
| `Libraries\Connector`, `Mailbox` | legătura cu un nod din spatele unui NAT |
| `Libraries\Endpoint` | ce răspunde un nod altui nod |
| `Libraries\Installer` | instalare fără linie de comandă |
| `setup/cluster-setup.php` | instalare, adăugare de noduri și monitorizare din browser |
| `Libraries\Capture` | tabelele replicate, triggerele, notițele, structura (`schema()`, `install()`, `remove()`, `local()`) |
| `Authentication\NodeAuthenticator` | autentificator Shield pentru noduri și tick |
