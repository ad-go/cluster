# Concepte

## Noduri și roluri

Fiecare hosting este un **nod**: aceeași aplicație și propria bază de date.

| Rol | Ce face |
|---|---|
| `primary` | singurul care scrie; trimite modificările celorlalți |
| `replica` | primește modificările; trimite scrierile la primar |
| `none` | încă neinstalat |

```
            www.example.com
          /        |        \
   n1 (primar)  n2 (replică)  n3 (replică)
      │  ──── modificări ────►  │
```

## Gateway

Un filtru rulat înaintea aplicației decide unde se execută cererea:

- citirile anonime din `localPaths` sunt servite de nodul care le-a primit;
- restul (scrieri, cereri cu sesiune sau cu antet `Authorization`) merg la primar;
- după o scriere, vizitatorul citește câteva secunde tot de la primar (`stickySeconds`),
  ca să vadă ce tocmai a salvat.

## Jurnalul și epoca

Fiecare modificare primește un număr consecutiv (`head`) și **epoca** primarului care a
făcut-o. Epoca crește la fiecare schimbare de primar și are un singur proprietar: un nod
devine primar doar cu voturile majorității. Fiecare intrare are și un hash legat de cea
anterioară, deci două istorii diferite nu pot fi confundate.

## Majoritate și lease

O scriere reușește după ce o au cel puțin două noduri din trei; nu se așteaptă și al
treilea. Un primar care nu mai are majoritate se oprește din scris după `leaseSeconds`,
înainte ca o replică să poată porni alegeri (`electionTimeout`).

!!! note
    Cu două noduri nu există failover automat și nici confirmare majoritară.

## Joburi și tick

Tot ce poate eșua (trimiterea modificărilor, alegerile, copia completă) rulează ca job
Queue, pornit periodic de Tasks. Fără cron local, ciclul este pornit de un URL de „tick”.
Joburile lungi lucrează `jobBudget` secunde și continuă la rularea următoare.
