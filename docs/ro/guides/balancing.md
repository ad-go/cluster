# Balansarea vizitatorilor

Gateway-ul decide unde se **execută** o cerere. Balansarea decide la ce nod **vine**
vizitatorul, ca nodurile să împartă munca și ca un nod căzut să fie ocolit.

```
cluster.balance = true
```

!!! warning
    Vizitatorii văd apoi adresa unui nod (`n2.example.com`), nu pe cea comună.
    Funcția a fost încercată doar local, cu Chromium.

## Cum funcționează

1. La prima pagină, browserul este trimis la o pagină de start
   (`cluster/balance/start`).
2. Pagina măsoară din browser toate nodurile (`cluster/balance/ping`) și merge la cel cu
   cel mai mic timp: rețeaua, așa cum o vede vizitatorul, plus încărcarea raportată de nod.
   Alegerea se păstrează; nu se sare între noduri pentru diferențe mici.
3. Un service worker (`cluster/balance/worker`) ține pagina de start în browser. Dacă
   nodul nu mai răspunde, pagina se deschide din browser și duce vizitatorul la alt nod.
4. Un nod aglomerat (timp mediu peste `balanceBusyMs`) sau nesănătos trimite el însuși
   pagina la un nod mai bun, cel mult o dată pe vizită.

Sunt mutate doar încărcările de pagină făcute de un om în browser. Formularele, cererile
AJAX și API, roboții și cererile trimise de alt nod rămân neatinse.

## Ce trebuie pregătit

- Puneți paginile publice în `cluster.localPaths`; altfel orice nod trimite cererea tot
  la primar și balansarea nu aduce nimic.
- Utilizatorii logați nu sunt mutați de server cât `balanceSharedCookies = false`. Dacă
  sesiunea e valabilă pe toate nodurile (`Config\Cookie::$domain = '.example.com'`),
  puneți `cluster.balanceSharedCookies = true`.
- Textele paginii de start sunt în `Language/{en,ro}/Cluster.php`, iar pagina se poate
  înlocui prin `Config\Cluster::$views['balance']`.

## Oprire

`cluster.balance = false`. Rutele răspund atunci 404, iar service worker-ul rămas în
browsere nu mai găsește pagina de start și lasă cererile să treacă.

## Limite

- La prima vizită, dacă nodul la care trimite DNS-ul e căzut, pagina de start nu se
  poate încărca. Pagina păstrată în browser ajută doar vizitatorii care au mai fost.
- Service worker-ul există doar pe adresele prin care vizitatorul a trecut prin pagina
  de start.
