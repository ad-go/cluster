# Nod în spatele unui NAT

Un server care nu poate fi accesat din internet (din birou, fără adresă publică) poate fi nod în
cluster. În lista nodurilor apare fără adresă:

```ini
cluster.nodes = "n1=https://n1.example.com/,n2=https://n2.example.com/,n3=https://n3.example.com/,birou=nat"
```

El deschide toate conexiunile: ține câte o cerere deschisă la fiecare nod cu adresă publică, primește
prin ea ce i s-ar fi trimis la adresa lui și dă răspunsurile înapoi pe aceeași cale. O scriere din
cluster ajunge la el de obicei în mai puțin de o secundă.

## Ce face și ce nu

| | |
|---|---|
| primește datele, le verifică, ia copii complete | ca orice replică |
| scrierile făcute prin el | sunt trimise la primar, ca de pe orice replică |
| oprire, pornire, editare, scoatere, verificare | de pe pagina oricărui nod, cât este conectat |
| vot, majoritate | nu; cu trei noduri publice majoritatea rămâne 2 din 3, cu sau fără el |
| primar | niciodată |
| balansarea vizitatorilor | nu participă |

## Cu internetul căzut

- Clusterul nu îl așteaptă: scrierile celorlalte noduri merg mai departe, fără întârziere.
- El răspunde în continuare la citiri, cu datele pe care le are.
- **Scrierile făcute prin el sunt refuzate (503)** până revine legătura.
- La revenire ia din jurnal ce a pierdut sau, dacă jurnalul (`logKeep`) nu mai ajunge, o copie
  completă. Află singur și dacă între timp s-a schimbat primarul sau lista nodurilor.

## Instalare

Pe server: aplicația CodeIgniter 4, o bază de date **goală** trecută în `.env` și `app.baseURL` cu adresa
lui din rețeaua locală. Nodul are nevoie și de un server web pentru această adresă.

### Cu Composer, din linia de comandă

În `composer.json` al aplicației:

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/ad-go/cluster" }]
```

```sh
composer require ci4-cluster/cluster:^1.1
php spark shield:setup        # răspundeți „n” la migrare: baza trebuie să rămână goală
php spark cluster:setup birou
php spark cluster:join birou https://n1.example.com/     # cere cheia clusterului
```

Apoi, în fiecare minut (cron sau, pe Windows, planificatorul de activități), cu utilizatorul serverului web:

```sh
php spark cluster:connect
```

`cluster:connect` face lucrul periodic și ține conexiunile aproximativ un minut. Cheia se poate da și prin
variabila de mediu `CLUSTER_KEY`. Cu `--url` se dă altă adresă locală decât `app.baseURL`.

### Din browser

1. Puneți aplicația pe server și deschideți acolo `cluster-setup.php`.
2. Bifați **intră într-un cluster existent**, apoi completați adresa unui nod din cluster, cheia
   clusterului, codul de instalare și baza de date. Adresa nodului este cea din rețeaua locală.
3. Programați tick-ul în fiecare minut, pe server sau pe alt calculator din rețea:
   `curl -s "http://adresa-locală/cluster/tick?key=…"`. Fără el nodul nu este conectat.

După `cluster:setup` fișierul `.env` are deja o cheie, iar pagina o cere în loc să arate formularul:
pe un nod pregătit cu Composer folosiți `cluster:join`.

Nodurile publice trebuie să răspundă toate și să aibă aceeași listă. Serverul trebuie să își poată
deschide propria adresă: așa ajung la pagina lui de administrare cererile venite din cluster.

## Ce nu trebuie sincronizat pe el

În `.env` al nodului din spatele NAT-ului (pe celelalte noduri nu au efect):

```ini
cluster.natExcludeTables = "istoric_awb,loguri"
cluster.natExcludeWritable = "orders,uploads/tmp"
```

Sau invers, doar ce să fie sincronizat:

```ini
cluster.natIncludeTables = "customers,products"
cluster.natIncludeWritable = "orders"
```

- `natIncludeTables` este ignorată dacă există `natExcludeTables`; `natIncludeWritable` este
  ignorată dacă există `natExcludeWritable`. Tabelele și directoarele se pot alege independent.
- Cu `natIncludeTables`, și tabelele create mai târziu rămân nesincronizate pe nod.
- Cu `natIncludeWritable`, din `writable` se sincronizează doar directoarele trecute; ce e în
  afara lui `writable` (codul) nu este atins de setare.
- Toate nodurile trebuie să aibă o versiune a pachetului care cunoaște `natIncludeTables`;
  una mai veche i-ar trimite nodului toate rândurile.

**Tabele** (nume exacte, fără prefix)

- Rândurile lor nu sunt trimise nodului, nici în copia completă. În jurnalul lui ajung doar numele tabelei și cheia rândului.
- Tabela există totuși pe nod, goală la început, ca aplicația să meargă; coloanele noi apar și acolo.
- Programele de pe nod pot scrie în ea; ce scriu rămâne doar acolo. Scrierile venite din browser merg
  în continuare la primar.
- Ștergerea tabelei în cluster nu o șterge și de pe nod.
- Scoasă din listă, tabela este din nou sincronizată: nodul ia singur o copie completă, iar ce avea
  doar el în ea se pierde.
- Nu excludeți o tabelă în care nodul scrie rânduri legate prin cheie străină, fără `CASCADE`, de o tabelă
  sincronizată: ștergerea rândului părinte ar fi refuzată acolo.

**Subdirectoare din `writable`** (contează doar cu [sincronizarea fișierelor](files.md) pornită)

- Căi față de `writable`, cu tot ce conțin; se poate folosi `*`.
- Ce are nodul în ele rămâne neatins. Scoase din listă, devin din nou ca pe primar.

Modificările se aplică de la tick-ul următor. **Verifică acum** arată lista și semnalează tabelele care nu există.

## Tabele în ambele sensuri

Pentru o aplicație care trebuie să scrie și pe nodul din spatele NAT-ului, chiar fără legătură.
În `.env` al nodului, **înainte de a-l înscrie** (altfel își preia tabelele de la cluster):

```ini
cluster.twoWayTables = "customers:code,products:barcode+customer"
cluster.twoWaySum = "products.quantity"
# cluster.twoWayWrite = true
```

După nume vin coloanele care împerechează rândurile; id-urile rămân proprii fiecărei părți.
Nodul compară periodic ce are el și ce are primarul cu ce aveau amândoi la ultima rulare:

| Situație | Rezultat |
|---|---|
| câmp schimbat într-o singură parte | acea valoare |
| schimbat în ambele | câștigă nodul, cu avertisment în jurnal |
| coloană din `twoWaySum` schimbată în ambele | diferențele se adună |
| rând șters într-o parte | șters și în cealaltă |
| multe ștergeri deodată | reținute până la `php spark cluster:twoway --force` |
| rând refuzat de primar (cheie ocupată de alt rând) | restul trec; el e raportat la `refused` și reîncercat la fiecare rulare, până rezolvați ciocnirea |

- **Prima rulare:** nodul este sursa; ce există doar în cluster se șterge. Tabela lipsă din cluster este creată.
- **`twoWayWrite`** este oprit implicit: nodul doar trimite, iar în baza lui nu se scrie nimic.
  `php spark cluster:twoway` arată la `would` ce ar scrie.
- **`twoWayPrivate`** (implicit `*.pwd*`, `*.password*`, `*.api_key*`, `*.iban`): coloane care nu
  pleacă de pe nod și nu sunt scrise din cluster.
- Un nod cu asemenea tabele urmează doar ce spune `natIncludeTables` (implicit nimic), nu primește
  cod de la primar (doar directoarele din `natIncludeWritable`) și își servește singur vizitatorii.
- La instalare se adaugă în bază doar tabelele clusterului, ale cozii și `settings`; migrările aplicației și
  ale Shield nu se rulează pe acest nod.
- **Înscrierea** se face cu `php spark cluster:join`; numai așa baza nodului poate fi nevidă.
  `natExcludeTables` trebuie să lipsească, iar tabelele din `natIncludeTables` să nu existe în ea.
- Fiecare tabelă are nevoie de cheie primară pe o coloană. Fără triggere pe ea.
- Fiecare rulare citește tabela întreagă: potrivit pentru mii de rânduri, nu pentru milioane.

## Foldere în ambele sensuri

Fișierele pleacă în mod normal numai de la primar. Pentru folderele din `writable` în care scrie și nodul
din spatele NAT-ului:

```ini
# .env al nodului
cluster.twoWayFiles = "orders"
cluster.twoWayWrite = true
```

Primarul trebuie să sincronizeze acele foldere (`cluster.files`, `cluster.filePaths`, de exemplu
`writable/orders`); de la el ajung pe replici. Regulile sunt cele de la tabele, cu o deosebire: la prima
rulare nu se șterge nimic, fișierele aflate într-o singură parte se copiază în cealaltă.

| Situație | Rezultat |
|---|---|
| fișier nou sau modificat într-o parte | ajunge în cealaltă |
| modificat în ambele | câștigă nodul |
| șters într-o parte | șters și în cealaltă |
| multe ștergeri deodată | reținute până la `php spark cluster:twoway --force` |
| mai vechi decât `fileNewerThan` | lăsat unde e, nu se șterge |

Fără `twoWayWrite`, nodul trimite fișierele, iar din cluster nu scrie nimic. Ce e înlocuit sau șters
rămâne `fileTrashDays` zile în `writable/cluster/trash`, pe ambele părți. Se poate scrie numai în
`writable`, numai în ce sincronizează primarul.

Rândurile din tabelele în ambele sensuri sunt scrise ca de o aplicație obișnuită, deci triggerele ei
rulează. Înaintea scrierii pachetul anunță evenimentul `cluster.twoway` (nodul de unde vin, conexiunea);
în `app/Config/Events.php` se poate pune, de exemplu, utilizatorul cerut de triggere de audit:

```php
Events::on('cluster.twoway', static function (string $node, $db) { $db->query('SET @app_user_id = 1'); });
```

## Setări

| Setare | Implicit | Descriere |
|---|---|---|
| `natWait` | `25` | Cât ține o cerere deschisă (secunde); micșorați-o dacă hostingul întrerupe cererile lungi |
| `natExcludeTables` | `[]` | Tabele pe care nodul nu le urmează |
| `natIncludeTables` | `[]` | Doar aceste tabele; ignorată dacă există `natExcludeTables` |
| `natExcludeWritable` | `[]` | Subdirectoare din `writable` pe care nu le urmează |
| `natIncludeWritable` | `[]` | Doar aceste subdirectoare din `writable`; ignorată dacă există `natExcludeWritable` |
| `natRun` | `57` | Cât ține conexiunile un tick (secunde), adică până la următorul |

Fiecare nod public ține ocupat un proces PHP cât timp nodul este conectat; în așteptare nu
folosește baza de date.
