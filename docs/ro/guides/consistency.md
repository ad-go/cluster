# Consistență și reparare

## Starea unei replici (`sync=`)

| Stare | Înseamnă | Citiri din `localPaths` |
|---|---|---|
| `ok` | la zi și auzită în ultimele `leaseSeconds` | răspunde singură |
| `behind` | îi lipsesc intrări | de la primar |
| `copy` | are nevoie de o copie completă; o cere singură | de la primar |
| `loading` | tabelele sunt în curs de înlocuire | de la primar; fără primar, 503 |
| `broken` | datele nu sunt ale clusterului; așteaptă administratorul | de la primar; fără primar, 503 |

Fără primar, o replică `ok`, `behind` sau `copy` răspunde cu ce are, deci posibil cu date vechi.
Un nod `broken` sau `loading` nu candidează la alegeri.

## Divergență

Fiecare intrare din jurnal are un hash legat de cea anterioară, deci o replică observă
imediat când istoria ei nu este a primarului. Ce urmează depinde de cauză:

| Cauză | Ce se întâmplă |
|---|---|
| Fost primar cu scrieri neconfirmate (din altă epocă decât a primarului) | `copy`: ia singur o copie completă |
| Fost primar cu rânduri scrise, dar netrecute în jurnal înainte să cadă | `copy`: copie completă automată (`broken` cu `autoResync = false`) |
| Scriere directă într-o tabelă replicată, pe o replică | refuzată de trigger |
| Primar restaurat dintr-un backup (replicile au mai mult, din aceeași epocă) | `broken`: decide administratorul |
| Date diferite deși jurnalele coincid (găsit de verificare) | `broken`: decide administratorul |

Pentru `broken`: salvați din panoul de hosting baza nodului dacă are date care vă trebuie,
apoi apăsați **Resincronizează** pe el. Jurnalul înlocuit se păstrează în
`writable/cluster/discarded-*.jsonl` (ultimele 5).

!!! danger "Primar restaurat din backup"
    Datele mai noi sunt doar pe replici, iar resincronizarea le șterge. Exportați-le întâi.
    Până la resincronizare scrierile dau 503.

## Verificarea datelor

`cluster:queue verify`, zilnic (`verifyAt`) sau din pagina de control, compară sume de
control și găsește și rândurile modificate direct în baza unui nod. Replica diferită de
majoritate devine `broken`. Dacă **primarul** diferă de majoritate, doar se raportează.

## Jurnal și copie completă

Jurnalul păstrează ultimele `logKeep` intrări. O replică rămasă mai în urmă, sau un nod
reinstalat, primește o copie a tabelelor:

1. primarul scrie copia într-un fișier, câte o parte la fiecare cerere a replicii, citind
   tabelele în ordinea cheii primare, câte `loadRows` rânduri;
2. replica o descarcă în bucăți de `snapshotChunk` octeți;
3. replica își înlocuiește tabelele, câte `loadRows` rânduri pe tranzacție.

Toți pașii continuă de unde au rămas dacă cererea se termină sau nodul repornește, iar
scrierile nu așteaptă. Ce se schimbă în timpul copiei vine apoi din jurnal, păstrat de la
poziția copiei încă o oră după ultima ei folosire, chiar peste `logKeep`. Dacă structura unei tabele se schimbă
între timp, copia începe din nou.

Verificarea datelor oprește scrierile cât citește o tabelă, pe rând pentru fiecare.
