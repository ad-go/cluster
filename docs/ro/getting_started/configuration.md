# Configurare

Fiecare setare se poate da în `.env` (`cluster.nume`) sau în `app/Config/Cluster.php`.
Listele se scriu în `.env` separate prin virgulă. `.env` are prioritate.

!!! note "Excepție"
    `localPaths`, `spread`, `maxForwards`, `files`, `filePaths` și `fileExclude` salvate cu `setting()` au prioritate pe tot clusterul.
    Vezi [Setări din mers](../customization/runtime_settings.md).

Temporizările trebuie să fie identice pe noduri, cu `electionTimeout > leaseSeconds`.


## Identitate

| Setare | Implicit | Descriere |
|---|---|---|
| `nodeName` | `''` | Numele unic al nodului |
| `nodes` | `''` | Toate nodurile: `n1=https://…/,n2=…,n3=…` |
| `clusterKey` | `''` | Secretul comun, minim 32 de caractere |
| `stopped` | `false` | Nodul este oprit: nu ia parte la cluster și răspunde cu 503 ([detalii](../quick_start_guide/browser_setup.md)) |

## Ce se replică

| Setare | Implicit | Descriere |
|---|---|---|
| `localTables` | `[]` | Tabele care rămân pe nodul lor, pe lângă cele lăsate deja deoparte; restul bazei se replică |
| `capture` | `'auto'` | Cum sunt observate schimbările: `auto`, `triggers` sau `queries` (fără triggere, în PHP) |
| `captureSweep` | `3600` | Cu `queries`: la câte secunde se compară toate tabelele; 0 = niciodată |
| `structureCheck` | `5` | Structura bazei e verificată înainte de scrierea în jurnal cel mult o dată la atâtea secunde; 0 = la fiecare scriere |
| `unconfirmedStatus` | `503` | Starea HTTP a unei cereri salvate pe primar, dar neconfirmată de majoritate; 503 înlocuiește pagina |
| `volatileColumns` | `['last_active', 'last_used_at', 'updated_at']` | Un update doar pe aceste coloane nu se replică singur și e permis și pe replici |
| `dbGroup` | `''` | Baza de date replicată: un grup din `Config\Database`; gol = cel implicit |
| `autoResync` | `true` | Fostul primar cu scrieri neconfirmate ia singur o copie completă |

## Gateway

| Setare | Implicit | Descriere |
|---|---|---|
| `localPaths` | `[]` | Tipare GET pe care orice nod le poate servi (fără pagini cu formulare) |
| `spread` | `false` | Împarte cererile locale între noduri (când DNS duce la unul) |
| `maxForwards` | `4` | Câte cereri pot aștepta simultan primarul |
| `forwardWait` | `3` | Cât așteaptă o cerere un loc, apoi 503 (secunde) |
| `stickyCookies` | `['ci_session', 'remember']` | O cerere cu aceste cookie-uri merge la primar |
| `stickySeconds` | `10` | După o scriere, vizitatorul citește de la primar atâtea secunde; 0 = oprit |

## Fișiere

| Setare | Implicit | Descriere |
|---|---|---|
| `files` | `false` | Ține fișierele aplicației la fel pe toate nodurile; primarul e sursa |
| `filePaths` | `['app', 'public', 'vendor', 'writable', 'spark', 'composer.json', 'composer.lock']` | Foldere și fișiere sincronizate, relativ la folderul aplicației |
| `fileExclude` | `['.git', 'writable/cache', 'writable/logs', 'writable/debugbar']` | Lăsate în pace pe fiecare nod; un tipar fără `/` se încearcă pe orice nume din cale |
| `fileChunk` | `524288` | Octeți de conținut de fișier pe cerere |
| `fileNewerThan` | `''` | Doar fișierele modificate recent: `1m`, `3m`, `6m`, `1y`; gol = toate |
| `fileTrashDays` | `7` | Zile cât rămâne în coș un fișier înlocuit sau scos; 0 = nu se păstrează |

## Balansarea vizitatorilor

| Setare | Implicit | Descriere |
|---|---|---|
| `balance` | `false` | Trimite fiecare vizitator la nodul care îi răspunde cel mai repede |
| `balanceRecheck` | `300` | Câte secunde un browser nu mai e trimis la pagina de start |
| `balanceBusyMs` | `800` | Peste acest timp mediu de răspuns (ms) nodul caută unul mai liber |
| `balanceGain` | `0.6` | Cât de bun trebuie să fie celălalt: 0.6 = cel mult 60% din timpul nostru |
| `balancePeerTtl` | `15` | Câte secunde se refolosesc măsurătorile celorlalte noduri |
| `balanceSharedCookies` | `false` | Sesiunea e valabilă pe toate nodurile: pot fi mutați și vizitatorii logați |

## Consens

| Setare | Implicit | Descriere |
|---|---|---|
| `autoFailover` | `true` | Alege alt primar când cel curent tace (3+ noduri) |
| `syncWrites` | `true` | Scrierea reușește doar cu majoritate |
| `heartbeatSeconds` | `45` | După câtă tăcere o replică cere un semn de viață |
| `leaseSeconds` | `90` | Cât mai scrie primarul fără majoritate |
| `electionTimeout` | `150` | După câtă tăcere pornesc alegerile |
| `electionJitterMs` | `3000` | Întârziere aleatoare înainte de alegeri (ms) |
| `clockSkew` | `300` | Diferența maximă de ceas între noduri (secunde) |

## Transport și întreținere

| Setare | Implicit | Descriere |
|---|---|---|
| `queue` | `'cluster'` | Numele cozii |
| `batchSize` | `200` | Intrări din jurnal trimise într-o cerere, cel mult |
| `batchBytes` | `524288` | …și cel mult aproximativ atâția octeți |
| `compress` | `true` | Comprimă ce își trimit nodurile |
| `timeout` | `10` | Timeout între noduri (secunde) |
| `connectTimeout` | `3` | Timeout de conectare (secunde) |
| `lockWait` | `10` | Cât așteaptă o scriere după cea anterioară (secunde) |
| `tickInterval` | `15` | Timp minim între două tick-uri ale unui nod (secunde) |
| `tickOnRequests` | `true` | Tick și după cereri obișnuite (doar PHP-FPM sau LiteSpeed) |
| `logKeep` | `10000` | Intrări păstrate în jurnal; 0 = toate |
| `snapshotChunk` | `262144` | Octeți pe bucată la descărcarea copiei complete |
| `loadRows` | `500` | Rânduri ale copiei încărcate pe tranzacție |
| `forwardTimeout` | `60` | Durata maximă a unei cereri trimise la primar (secunde) |
| `natWait` | `25` | Cât ține deschisă o cerere un [nod din spatele unui NAT](../guides/nat.md) (secunde) |
| `natRun` | `57` | Cât ține conexiunile un tick al lui (secunde) |
| `natExcludeTables` | `[]` | Doar în `.env` al lui: tabele pe care nu le urmează |
| `natIncludeTables` | `[]` | Doar aceste tabele; ignorată dacă există `natExcludeTables` |
| `natExcludeWritable` | `[]` | Doar în `.env` al lui: subdirectoare din `writable` pe care nu le urmează |
| `natIncludeWritable` | `[]` | Doar aceste subdirectoare din `writable`; ignorată dacă există `natExcludeWritable` |

## Queue și Tasks

| Setare | Implicit | Descriere |
|---|---|---|
| `cycleCron` | `'* * * * *'` | Expresia cron a ciclului și a workerului |
| `verifyAt` | `'4:30 am'` | Ora verificării datelor |
| `jobRetryDelay` | `60` | După câte secunde se reia un job unic eșuat |
| `jobMaxAttempts` | `60` | De câte ori cel mult |
| `jobBudget` | `15` | Cât lucrează un job sau workerul unui tick (secunde); mult sub limita PHP a hostingului |
| `jobStuckAfter` | `300` | După câte secunde e reluat un job al cărui worker a murit |

## Acces

| Setare | Implicit | Descriere |
|---|---|---|
| `controlEnabled` | `true` | Pagina `cluster/control` activă |
| `controlByKey` | `true` | Pagina acceptă cheia clusterului; opriți după crearea administratorului |
| `tickToken` | `''` | Secretul URL-ului de tick; gol = derivat din cheie |
| `maxKeyAttempts` | `5` | Chei greșite pe minut înainte de 429 |
| `adminUsername` | `'admin'` | Numele administratorului creat din pagină |
| `adminEmail` | `''` | Email implicit pentru administrator |
| `adminPassword` | `''` | Parolă implicită; ștergeți-o după creare |
| `views` | `…` | Vizualizările pachetului: `control`, `balance` |
