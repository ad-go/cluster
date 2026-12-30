# Note de dezvoltare

Tot ce trebuie pentru a continua lucrul la pachet fără alt context.

## Ce este

`ci4-cluster/cluster` (namespace `CI4Cluster`, PHP 8.2+): trei hostinguri LAMP doar cu FTP
lucrează ca un singur sistem. Se sprijină pe Shield, Settings, Tasks și Queue.
Documentația pentru utilizatori este în `docs/ro` și `docs/en`; începeți cu
`getting_started/concepts.md` și `quick_start_guide/replicating_data.md`.

## Harta codului (`src/`)

| Fișier | Rol |
|---|---|
| `Cluster.php` | fațada: stare, `write()`, `flush()`, ciclu, coadă, scoaterea unui nod |
| `Libraries/Capture.php` | ce tabele se replică, triggere sau observare în PHP, notițe → jurnal, structură |
| `Libraries/Replication.php` | trimiterea și primirea jurnalului, lanțul de hash-uri |
| `Libraries/Election.php` | vot, promovare |
| `Libraries/Snapshot.php` | copia completă |
| `Libraries/Verifier.php` | sume de control între noduri |
| `Libraries/Files.php` | sincronizarea fișierelor |
| `Libraries/Proxy.php`, `Balancer.php` | gateway-ul și balansarea vizitatorilor |
| `Libraries/Doctor.php` | verificarea hostingului și scrierea de probă |
| `Libraries/Endpoint.php` | ce răspunde un nod altui nod, venit prin HTTP sau prin legătura unui nod NAT |
| `Libraries/Connector.php`, `Mailbox.php` | nodul din spatele unui NAT: legăturile deschise de el și cutia (fișiere) din care primește |
| `Libraries/Installer.php` | instalarea unui nod |
| `Config/Cluster.php` | toate setările (fiecare se poate da din `.env`) |
| `setup/cluster-setup.php` | din browser: instalare, adăugarea, oprirea, pornirea, editarea și scoaterea nodurilor, monitorizare, verificare |

Tabele: `cluster_state`, `cluster_mode`, `cluster_log`, `cluster_peers`,
`cluster_changes` (notițe: `u`/`d` rând, `t` tabelă, `k` rând cu cheie cunoscută,
`s` structură, `a` coloane adăugate), `cluster_rows` (amprente). O singură migrare.

Operații în jurnal: `upsert`, `delete`, `rows` (tabele fără cheie primară), `define`,
`alter`, `drop`.

## Reguli ale proiectului

- Fără istoric și fără cod de compatibilitate: o singură migrare, fără CHANGELOG.
- Documentația nu menționează alte baze de date decât MySQL/MariaDB.
- Tot ce se poate setează din `.env`; rutele sunt validate prin Shield.
- Hostingul are doar FTP: nimic nu are voie să depindă de linia de comandă.

- Structura unei tabele ajunge în jurnal înaintea rândurilor ei: `harvest()` se oprește dacă o tabelă
  notată are alte coloane decât cele știute, iar `flush()` reia după `refresh()`. O replică nu aruncă
  niciodată o coloană necunoscută; ia o copie completă.
- Rândurile se aplică unul câte unul; `Replication::makeRoom()` eliberează valorile unice încă ocupate.

- Un nod NAT (`cluster.nodes`: `nume=nat`) nu votează, nu este primar și nu intră în `size()`; `voters()` în loc de
  `peers()` oriunde se numără. `Mailbox` nu folosește CodeIgniter: o încarcă și `cluster-setup.php`.
- `natExcludeTables` intră în `Capture::local()` numai pe nodul NAT, deci `local()` poate diferi între noduri: orice
  comparație de tabele ține cont de `excluded` (`Verifier`, `Doctor`). Primarul golește `payload`, hash-ul rămâne cel original.
- Structura tabelelor este schimbată de un singur proces odată (`Cluster::structureLock()`): copia completă sau jurnalul.
- Înainte de a aștepta alte noduri se apelează `Cluster::keepConnection()`: unele servere închid conexiunile inactive după 10 s.
- Cererea ținută deschisă trebuie să ajungă la primar înaintea celei care cere livrarea (`Connector::AFTER`).

## Teste

`tests/e2e/*.sh <dir>` rulează pe trei aplicații CodeIgniter locale, `<dir>/n1..n3`,
pe porturile 8101–8103, cu motorul de test SQLite. Fiecare aplicație are nevoie de:

1. CodeIgniter 4.7 cu Shield, Settings, Tasks, Queue și acest pachet în `vendor/`;
2. `php spark shield:setup` și `php spark cluster:setup n1` (n2, n3);
3. `tests/e2e/app/Web.php` în `app/Controllers`, `ProductModel.php` în `app/Models`,
   migrarea `Products` în `app/Database/Migrations`, rutele din antetul `Web.php`;
4. în `Config/Database.php`: `foreignKeys => true`, `busyTimeout => 5000`, baza
   `writable/node.db`; în `Config/Cluster.php`: `localPaths = ['list']`;
5. în `.env`: cheia și nodurile din `lib.sh`, `leaseSeconds = 4`, `electionTimeout = 7`,
   `heartbeatSeconds = 2`, `tickInterval = 0`, `electionJitterMs = 700`, `maxForwards = 2`.

Suitele: `cluster`, `partition`, `consistency`, `hardening`, `database` (cu triggere),
`queries` (fără triggere), `files`, `balance`, `setup`, `setup_stop`, `setup_edit`,
`setup_remove`, `setup_remote`, `nat`, `nat_away`, `nat_exclude`, `setup_browser` (cele `setup*`
și `balance` cer Python cu Playwright). `tests/e2e/README.md` le descrie.
`tests/e2e/prepare.sh <dir>` face toată pregătirea de mai sus, iar `all.sh <dir>` rulează suitele în
paralel, în aproximativ 5 minute. Lista se completează cu `unique`, `structure` și `mariadb` (cu Docker, se pornește separat; încercat
cu `mysql:5.7`, `mariadb:10.5` și `mariadb:11.4`).

Documentația HTML: `mkdocs build -f mkdocs.yml`, apoi `-f mkdocs.en.yml`.

## Ce nu a fost încercat niciodată

- Baze de milioane de rânduri, încărcare (`mariadb.sh` merge până la sute de mii de rânduri).

Primul pas pe un hosting real: instalare cu `cluster-setup.php`, apoi „Verifică acum”.

## Puncte deschise

- Copia completă citește într-o singură cerere tabelele fără cheie primară sau cu chei `ENUM` și altele asemenea.
- Verificarea datelor citește fiecare tabelă întreagă, cu scrierile oprite; pe tabele mari poate depăși `timeout`.
- Fără triggere, o scriere cu altă condiție decât cheia primară compară toată tabela.
- Testele nu deosebesc calea rapidă de comparația întregii tabele și nu acoperă separat
  verificarea tabelă cu tabelă.
- Nu există teste PHPUnit.
