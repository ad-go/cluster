# Replicarea datelor

Se replică **toată baza de date** declarată în `.env` (`database.default.*`), mai puțin
tabelele care țin de un singur nod. Nu se declară tabele și nu se adaugă nimic în modele.

## Cum funcționează

Clusterul observă schimbările în unul din două feluri, ales la instalare (`capture`):

| | `triggers` | `queries` |
|---|---|---|
| Când | baza permite crearea de triggere | utilizatorul bazei nu are dreptul `TRIGGER` |
| Cine observă | baza de date | PHP, la fiecare interogare de scriere făcută prin CodeIgniter |
| Scrieri ale altor programe | observate pe loc | găsite de comparația periodică (`captureSweep`, implicit o oră) |
| Scriere directă pe o replică | refuzată de bază | nu este oprită; o găsește verificarea zilnică |
| Cost | o notiță pe rând schimbat | insert cu id nou, update și delete după cheia primară: doar rândurile atinse; altfel tabela scrisă este comparată toată |

Cu `capture = auto` (implicit) se încearcă triggerele și, dacă baza le refuză, se trece
singur pe `queries`. După ce utilizatorul primește dreptul, **Instalare / actualizare** din
`cluster/control` revine la triggere. Starea nodului arată felul folosit.

### Cu triggere

1. La instalare, fiecare tabelă replicată primește trei triggere (insert, update, delete).
2. Pe primar, triggerul notează rândul schimbat în `cluster_changes`, în aceeași tranzacție
   cu scrierea. O scriere anulată nu lasă nimic.
3. La sfârșitul cererii, notițele devin intrări în jurnal: fiecare rând, așa cum este în acel
   moment. Jurnalul ajunge la replici înainte ca răspunsul să plece.
4. Pe o replică, triggerul **refuză** scrierea. Doar clusterul poate schimba acolo tabelele
   replicate, când aplică ce a trimis primarul.

### Fără triggere

1. La instalare se păstrează în `cluster_rows` o amprentă a fiecărui rând replicat.
2. Orice interogare de scriere trecută prin CodeIgniter (model, Query Builder, `query()`)
   marchează tabela ei; la `UPDATE` și `DELETE`, și tabelele legate prin chei străine.
3. La sfârșitul cererii, rândurile a căror cheie se vede din interogare sunt verificate
   direct, iar celelalte tabele marcate sunt comparate cu amprentele. Rândurile noi,
   schimbate și dispărute devin intrări în jurnal și pleacă la replici înainte de răspuns.

!!! note
    O scriere cu altă condiție decât cheia primară citește toată tabela. Pe tabele de sute
    de mii de rânduri, astfel de scrieri devin vizibil mai lente.

Scrierile unei comenzi `spark` pleacă la replici când comanda se termină. Ale altor
programe ajung la ciclul următor.

## Ce rămâne pe fiecare nod

| Tabele | De ce |
|---|---|
| `cluster_*` | starea și jurnalul nodului |
| `queue_jobs`, `queue_jobs_failed` | fiecare nod își are propriile joburi |
| `migrations` | lista migrărilor rulate pe nod |
| `auth_logins`, `auth_token_logins` | Shield notează încercările de autentificare acolo unde au loc |
| tabela de sesiuni, cu sesiuni în baza de date | fiecare cerere o scrie |
| cele din `localTables` | alese de voi, în `app/Config/Cluster.php` |

Restul se replică, inclusiv conturile Shield (utilizatori, identități, grupuri,
permisiuni, remember-me) și tabela Settings.

Cheile primare pe mai multe coloane sunt acceptate. O tabelă **fără cheie primară** se
replică și ea: rândurile ei sunt deosebite după conținut, iar jurnalul spune câte rânduri
cu un anumit conținut trebuie să existe. Pentru ea, fiecare scriere costă o citire a
întregii tabele, deci o cheie primară rămâne de preferat pe tabelele mari.

## Structura bazei

Structura urmează primarul, prin jurnal, în ordine cu datele:

- **tabelă nouă**: replicile o creează, cu indecși și chei străine, apoi îi primesc rândurile;
- **coloane adăugate**: replicile adaugă aceleași coloane; niciun rând nu e trimis din nou;
- **altă modificare** (alt tip, coloană ștearsă) sau tabelă **ștearsă și creată din nou**:
  replicile o fac din nou după definiția primarului și îi primesc din nou toate rândurile;
- **tabelă ștearsă**: dispare și de pe replici.

Rulați migrările doar pe primar. Clusterul observă schimbarea la următoarea scriere sau,
cel târziu, la ciclul următor.

!!! note
    Când o tabelă e făcută din nou, rândurile ei sunt trimise din nou. Până sosesc toate,
    o replică are tabela incompletă.

## Coloane volatile

Un update care schimbă doar coloane din `volatileColumns` (implicit `last_active`,
`last_used_at`, `updated_at`) nu se replică singur și este permis și pe replici. Așa,
un token API folosit pe o replică nu produce o scriere în tot clusterul.

## Scrieri care nu au voie să se piardă

```php
cluster()->write(static function () use ($id) {
    db_connect()->table('orders')->where('id', $id)->update(['paid' => 1]);
});
```

`write()` este o tranzacție care se întoarce abia după ce majoritatea are datele și
aruncă excepție altfel:

- `NotPrimaryException`: nodul nu este primar;
- `QuorumException` (HTTP 503): fără majoritate. `$e->saved = true` înseamnă salvat local,
  dar neconfirmat; nu repetați orbește operația.

În afara lui `write()`, o cerere ale cărei scrieri au fost salvate pe primar, dar nu au
putut fi confirmate de majoritate, primește antetul `X-Cluster-Unconfirmed: 1` și starea
din `unconfirmedStatus`. Cu 503 (implicit) pagina e înlocuită; cu altă stare, de exemplu
202, pagina aplicației rămâne și aplicația hotărăște ce arată.

## Date existente

Dacă primarul avea date înainte de instalare, apăsați **Înregistrează datele existente**
(sau `php spark cluster:queue seed`). Rândurile sunt notate și trimise în porții.

!!! warning
    Cu triggere, `TRUNCATE` nu se replică: folosiți `DELETE`.
