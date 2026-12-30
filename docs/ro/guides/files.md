# Sincronizarea fișierelor

Baza de date este replicată prin jurnal. Fișierele (codul aplicației și ce scrie ea în
`writable`) sunt ținute la fel pe toate nodurile de această funcție:

```
cluster.files = true
```

!!! warning
    Funcția a fost încercată doar local. Începeți cu fișiere pe care le aveți și în altă parte.

## Cum funcționează

1. **Primarul este sursa**, ca la baza de date.
2. La fiecare ciclu, replica întreabă primarul. Un singur răspuns scurt, o amprentă a
   tuturor fișierelor, spune dacă s-a schimbat ceva.
3. Dacă da, replica ia lista (căi, mărimi, amprente de conținut) și descarcă fișierele
   care diferă: mai multe într-o cerere, cele mari în bucăți. Un fișier ajunge la locul
   lui doar după ce conținutul primit a fost verificat.
4. La sfârșit scoate fișierele pe care primarul nu le are.

Lucrul este un job, `cluster-files`: merge `jobBudget` secunde și continuă la rularea
următoare de unde a rămas.

## Ce se sincronizează

| Setare | Implicit |
|---|---|
| `filePaths` | `app`, `public`, `vendor`, `writable`, `spark`, `composer.json`, `composer.lock` |
| `fileExclude` | `.git`, `writable/cache`, `writable/logs`, `writable/debugbar` |

Niciodată, orice ar spune setările: `.env` al nodului și folderul `writable/cluster`.

Un tipar fără `/` se încearcă pe fiecare nume din cale (`.git`, `*.tmp`); unul cu `/` este
o cale din folderul aplicației (`writable/logs`).

Sesiunile din `writable/session` sunt incluse: cu sesiuni pe fișiere, utilizatorii rămân
autentificați după un failover. Ca să le lăsați locale, adăugați `writable/session` la `fileExclude`.

Aceste opțiuni și `fileNewerThan` se pot schimba din mers, cu `setting()`, pe primar; replicile folosesc
lista primită de la el:

```php
setting('Cluster.files', false);                       // pauză
setting('Cluster.fileExclude', ['.git', 'writable/cache', 'writable/logs', 'writable/debugbar', 'writable/session']);
```

## Doar fișierele recente

```
cluster.fileNewerThan = "3m"
```

| Valoare | Se sincronizează fișierele modificate în |
|---|---|
| gol (implicit) | orice moment |
| `1m` | ultima lună |
| `3m` | ultimele 3 luni |
| `6m` | ultimele 6 luni |
| `1y` | ultimul an |

Contează data modificării fișierului pe primar. Fișierele mai vechi rămân cum sunt pe fiecare
nod: nu sunt copiate, înlocuite sau șterse, nici dacă le ștergeți pe primar. Limita se mută o
dată pe zi, la miezul nopții (UTC). O valoare scrisă greșit oprește sincronizarea cu o eroare.

- Un fișier urcat prin FTP primește, de regulă, data urcării, deci este socotit nou.
- Toate nodurile trebuie să aibă o versiune a pachetului care cunoaște setarea; unul mai vechi
  nu mai primește fișiere cât timp filtrul este pus (starea `old-package`).
- Ce a fost copiat și apoi a depășit vârsta rămâne pe replici.

## Actualizarea codului

Urcați codul nou prin FTP **doar pe primar**; replicile îl iau la ciclurile următoare.
Pentru o actualizare mare, puneți întâi sincronizarea pe pauză, urcați tot, apoi porniți-o
din nou, ca replicile să nu preia o stare pe jumătate. Dacă s-au schimbat migrările,
apăsați apoi **Instalare / actualizare** pe fiecare nod.

!!! warning
    Un fișier pus direct pe o replică este scos la următoarea sincronizare (ajunge în coș).
    Încărcările făcute de vizitatori trec prin gateway la primar, deci ajung unde trebuie.

## Siguranță

- **Coș.** Un fișier înlocuit sau scos este mutat întâi în `writable/cluster/trash/<data>/`,
  unde stă `fileTrashDays` zile.
- **Ștergeri multe.** Dacă replica ar avea de scos peste 30% din fișiere (și peste 20), nu
  scoate nimic și semnalează. Confirmați pe acel nod, din pagina de control
  (**Sincronizează fișierele, cu ștergerile reținute**) sau cu `php spark cluster:queue files --force`.
  Asta oprește un primar cu un folder gol sau nemontat să golească celelalte noduri.
- **Schimbarea primarului.** Noul primar devine sursa. Ce avea în plus vechiul primar
  ajunge în coșul lui, nu dispare.

## Stare

Pagina de control, `cluster-setup.php` și `cluster/api/status` arată pentru fiecare nod:

| Stare | Înseamnă |
|---|---|
| `off` | funcția e oprită |
| `source` | nodul e primar |
| `ok` | fișierele sunt cele ale primarului |
| `syncing` | mai sunt fișiere de luat |
| `held` | la zi, dar cu ștergeri reținute |
| `old-package` | nodul are o versiune prea veche pentru `fileNewerThan` |
| `indexing` | primarul încă își citește fișierele noi |

## Limite

- Un fișier încărcat pe primar ajunge pe replici la ciclul următor, nu pe loc. După un
  failover în acel interval, un rând din baza de date poate arăta spre un fișier care
  lipsește; el se găsește pe vechiul primar sau în coșul lui.
- Un fișier este recitit doar când i se schimbă mărimea sau data modificării.
- În timpul unei actualizări de cod, nodurile pot avea câteva minute versiuni diferite.
- Folderele goale nu se sincronizează.
