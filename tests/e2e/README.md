# Teste end-to-end (3 noduri)

`prepare.sh <dir>` face totul de la zero (Composer, internet), iar `all.sh <dir> [suită…]` rulează
suitele în paralel, fiecare în rețeaua ei (Linux, ca root; `PYTHON=` spre un Python cu Playwright).

Manual: în `<dir>/n1..n3` trebuie câte o aplicație CI4 cu pachetul instalat, după `shield:setup`
și `cluster:setup`, cu fișierele din `app/`, rutele din antetul `Web.php` și temporizări
scurte în `.env` (vezi antetul `cluster.sh`). Cu SQLite puneți `busyTimeout` și
`foreignKeys` în `Config/Database.php`.

- `cluster.sh <dir>` — instalare web, conturi, API, failover, joburi, scrieri paralele
- `partition.sh <dir>` — partiție de rețea, comenzi, pagina de control
- `consistency.sh <dir>` — replică în urmă, primar restaurat, sume de control, copie completă
- `database.sh <dir>` — toată baza se replică singură: tabele noi, scrieri fără modele, chei compuse, structură, tabelele nodului
- `queries.sh <dir>` — același lucru fără triggere (`cluster.capture = queries`); cere ruta `run`
- `twoway.sh <dir>` — tabele sincronizate în ambele sensuri cu un nod din spatele unui NAT
- `files.sh <dir>` — sincronizarea fișierelor: noi, schimbate, șterse, mari, excluse, ștergeri reținute
- `hardening.sh <dir> [secțiune…]` — filtru CSRF, joburi întrerupte, porții, promovări simultane, nod blocat
- `balance.sh <dir>` — balansarea vizitatorilor; cu Python și Playwright, și într-un browser real
- `setup.sh <dir>` — scriptul de instalare: primul nod, două noduri adăugate prin FTP (server de test `ftpd.py`), monitorizare
- `setup_stop.sh <dir>` — oprirea și pornirea nodurilor, mutarea rolului de primar în timpul scrierilor
- `setup_edit.sh <dir>` — schimbarea adresei și a bazei de date a unui nod
- `setup_remove.sh <dir>` — un nod scos și adăugat din nou, un nod căzut
- `setup_remote.sh <dir>` — primul nod instalat prin FTP pe alt server
- `nat.sh <dir>` — nod în spatele unui NAT, într-o rețea separată (root, `ip`, `iptables`, `nsenter`)
- `nat_cli.sh <dir>` — același nod pus din linia de comandă (`cluster:join`, `cluster:connect`)
- `nat_away.sh <dir>` — același nod cu internetul căzut
- `nat_exclude.sh <dir>` — tabele și subdirectoare pe care nodul din NAT nu le urmează
- `setup_browser.sh <dir>` — același script într-un browser real
- `unique.sh <dir>` — valori unice mutate între rânduri
- `structure.sh <dir>` — coloane adăugate și completate imediat
- `indexes.sh <dir>` — indexuri schimbate singure; replica stricată nu își schimbă tabelele
- `mariadb.sh <dir> [imagine]` — MariaDB în Docker: fără dreptul TRIGGER, chei străine, copie mare în timpul scrierilor
- `bench.sh <dir>` — măsurători de timp
- `env.php <dir>/n1` — fiecare setare din Config\Cluster se poate da din `.env`

Fără CodeIgniter: `php tests/balance/choose.php`, `node tests/balance/start.test.js` și
`php tests/setup/env.php <folderul system al CodeIgniter>`.

Nu există teste PHPUnit.
