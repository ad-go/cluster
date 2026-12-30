# Instalare

Cerințe: trei hostinguri cu PHP 8.2+, extensiile `curl` și `mbstring`, MySQL sau MariaDB
cu tabele InnoDB, HTTPS și cereri HTTP permise între ele. Local: PHP și Composer.

!!! warning
    Pachetul a fost încercat pe hosting real doar cu puține date. Începeți cu date fără valoare.

## Cum arată

```
            www.example.com  (3 înregistrări A în DNS)
          /        |        \
   n1.example  n2.example  n3.example     fiecare: aplicația + baza lui MySQL
```

## 1. DNS și certificate (din panouri)

- `n1`, `n2`, `n3.example.com`: fiecare spre hostingul lui. Nodurile vorbesc între ele pe aceste nume.
- `www.example.com`: trei înregistrări A, câte una pe hosting, iar domeniul adăugat în fiecare panou.
- Certificat HTTPS pentru `www` pe toate trei. Emiterea automată prin HTTP (Let's Encrypt)
  poate eșua cu trei adrese: folosiți validare DNS sau copiați certificatul din panou.

DNS-ul rotativ nu verifică sănătatea nodurilor. Dacă furnizorul de DNS are verificări de
sănătate, îndreptați-le spre `cluster/health` (vezi [Monitorizare](../guides/monitoring.md)).
Dacă nu puteți avea 3 adrese, îndreptați `www` spre un nod și puneți `cluster.spread = true`
(acel nod devine însă punct unic de cădere).

## 2. Pregătire pe calculatorul vostru

Pachetul nu este pe Packagist. Adăugați în `composer.json` al aplicației folderul în care l-ați pus:

```json
"repositories": [{ "type": "path", "url": "../CI4-Cluster", "options": { "symlink": false } }]
```

```sh
composer require ci4-cluster/cluster
php spark shield:setup
php spark cluster:setup n1
```

`cluster:setup` creează `Config/Cluster.php` și `Config/Tasks.php`, adaugă gateway-ul în
`Config/Filters.php`, permisiunea
`cluster.manage` în `Config/AuthGroups.php`, helperii, șablonul în `.env` și pune
`cluster-setup.php` în `public/`.
Ce nu poate modifica singur vă spune.

Se replică toată baza de date declarată în `.env`, fără liste de tabele. Vezi [Replicarea datelor](../quick_start_guide/replicating_data.md).

## 3. `.env` (identic pe toate, în afară de adresă, nodeName și baza de date)

```
CI_ENVIRONMENT = production
app.baseURL = 'https://n1.example.com/'      # adresa publică a acestui nod

database.default.hostname = localhost
database.default.database = ...
database.default.username = ...
database.default.password = ...
database.default.DBDriver = MySQLi

cluster.nodeName   = n1
cluster.nodes      = "n1=https://n1.example.com/,n2=https://n2.example.com/,n3=https://n3.example.com/"
cluster.clusterKey = <cel puțin 32 de caractere aleatoare>
cluster.localPaths = "/,products*"      # doar pagini publice fără formulare
```

Fiecare nod se vizitează la adresa lui. Linkurile și redirecționările rămân pe nodul pe care a
intrat vizitatorul și atunci când cererea este executată de primar. Dacă folosiți și adresa
comună `www`, treceți-o în `$allowedHostnames` din `Config/App.php`.

Păstrați și `encryption`/`authtoken` identice pe noduri dacă le folosiți.
Urcați prin FTP aplicația cu tot cu `vendor/`. Document root: `public/`; `writable/` să
poată fi scris și să nu fie accesibil din web.

## 4. Mai departe

Continuați cu [Instalarea din browser](../quick_start_guide/browser_setup.md), care scrie
`.env` și copiază aplicația pe celelalte noduri, sau cu [Primul cluster, pas cu pas](../quick_start_guide/first_cluster.md).

## Actualizarea codului

1. Ștergeți `vendor/ci4-cluster/` de pe fiecare server și urcați-l din nou (suprascrierea
   prin FTP poate lăsa fișiere în plus).
2. Apăsați **Instalare / actualizare** pe fiecare nod.

Toate nodurile trebuie să ruleze același cod: actualizați-le unul după altul. Cu
[sincronizarea fișierelor](../guides/files.md) pornită, urcați codul doar pe primar.
