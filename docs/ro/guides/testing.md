# Testare

Testele end-to-end sunt în `tests/e2e/` și pornesc trei aplicații pe un singur calculator.
Pregătirea este descrisă în `tests/e2e/README.md`.

| Script | Acoperă |
|---|---|
| `cluster.sh <dir>` | instalare web, conturi, API, failover, joburi, scrieri paralele |
| `partition.sh <dir>` | partiție de rețea, comenzi, pagina de control |
| `consistency.sh <dir>` | replică în urmă, primar restaurat, sume de control, copie completă |
| `files.sh <dir>` | sincronizarea fișierelor: noi, schimbate, șterse, mari, excluse, ștergeri reținute |
| `database.sh <dir>` | toată baza: tabele noi, scrieri fără modele, chei compuse, structură, tabelele nodului |
| `queries.sh <dir>` | același lucru fără triggere (`capture = queries`) |
| `hardening.sh <dir>` | filtru CSRF, joburi întrerupte, lucru în porții, promovări simultane, nod blocat |
| `balance.sh <dir>` | balansarea vizitatorilor; cu Python și Playwright, și într-un browser real |
| `setup.sh <dir>` | scriptul de instalare: primul nod, două noduri adăugate prin FTP, monitorizare |
| `setup_stop.sh <dir>` | oprirea și pornirea nodurilor, mutarea rolului de primar în timpul scrierilor |
| `setup_edit.sh <dir>` | schimbarea adresei și a bazei de date a unui nod |
| `setup_remove.sh <dir>` | un nod scos și adăugat din nou, un nod căzut |
| `setup_remote.sh <dir>` | primul nod instalat prin FTP pe alt server |
| `nat.sh <dir>` | nod în spatele unui NAT: intrarea în cluster, livrare, fără vot, oprire și scoatere |
| `nat_away.sh <dir>` | același nod cu internetul căzut: recuperare, primar și listă schimbate, copie completă |
| `nat_exclude.sh <dir>` | tabele și subdirectoare pe care nodul din NAT nu le urmează |
| `setup_browser.sh <dir>` | același script într-un browser real (Python cu Playwright) |
| `unique.sh <dir>` | valori unice care trec de la un rând la altul |
| `structure.sh <dir>` | coloane adăugate și completate imediat, cu și fără triggere |
| `mariadb.sh <dir> [imagine]` | MariaDB sau MySQL real în Docker: utilizator fără dreptul `TRIGGER`, chei străine, copie de sute de mii de rânduri în timpul scrierilor, un nod în spatele unui NAT |
| `bench.sh <dir>` | măsurători de timp |
| `env.php <dir>/n1` | fiecare setare se poate da din `.env` |

`tests/balance/` verifică fără CodeIgniter decizia unui nod aglomerat (`choose.php`) și
scriptul paginii de start (`start.test.js`, cu Node). `tests/setup/env.php` verifică
scrierea fișierului `.env` de către scriptul de instalare.

`prepare.sh <dir>` face cele trei aplicații de la zero, iar `all.sh <dir>` rulează suitele în
paralel (Linux, ca root).

Nu există teste PHPUnit. Pe MariaDB rulează doar `mariadb.sh`; celelalte folosesc SQLite.

## Pe hostingul real

1. Instalați cu date fără valoare și verificați **Stare** pe toate nodurile.
2. Scrieți prin fiecare nod, apoi **Compară datele tuturor nodurilor**.
3. Opriți primarul, așteptați failover-ul, scrieți, reporniți-l și urmăriți cum revine.
