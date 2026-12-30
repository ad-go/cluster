# Primul cluster, pas cu pas

Calea manuală: aceleași fișiere și același `.env` urcate de voi pe toate nodurile.
[Instalarea din browser](browser_setup.md) face acești pași în locul vostru.

Presupunem că ați parcurs [Instalarea](../getting_started/install.md) și ați urcat fișierele.

## 1. Instalați fiecare nod

Deschideți `https://n1.example.com/cluster/control`, introduceți `clusterKey` și apăsați
**Instalare / actualizare**. Repetați pe `n2` și `n3`. Primul nod din `cluster.nodes`
devine primar. Pe MySQL, instalarea refuză tabelele care nu sunt InnoDB.

## 2. Porniți tick-ul

Pagina afișează `Tick URL`. Apelați-l în fiecare minut **pe fiecare nod**, din cronul
panoului sau dintr-un serviciu extern:

```sh
wget -q -O /dev/null --header="Authorization: Bearer <token>" https://n1.example.com/cluster/tick
```

Dacă serviciul nu trimite antete, folosiți `?key=<token>`.

## 3. Verificați

**Stare** pe fiecare nod trebuie să arate un singur `role=primary`, `sync=ok` și `ok` la
fiecare vecin. `https://n1.example.com/cluster/health` trebuie să răspundă `ok`.
Erorile de conectare înseamnă că hostingul blochează cererile spre celelalte noduri.

## 4. Creați administratorul

Pe primar, completați email și parolă (minim 12 caractere), apoi **Creează administratorul**.
Puneți apoi pe toate nodurile:

```
cluster.controlByKey = false
```

## 5. Date existente

Dacă primarul avea deja rânduri în tabelele replicate, apăsați **Înregistrează datele
existente**. Lucrul se face în porții, pe parcursul mai multor tick-uri. Replicile trebuie
să pornească fără date.

## 6. Încercați failover-ul

Opriți primarul (sau redenumiți `public/index.php`). În câteva minute alt nod devine
primar. Vezi [Failover](../guides/failover.md).
