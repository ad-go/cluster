#!/bin/bash
# Tabele sincronizate în ambele sensuri cu un nod din spatele unui NAT (twoWayTables).
# Utilizare: twoway.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/nat_prepare.sh" "$1"
exe() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(8000); $d->exec($argv[2]) or exit(1);' "$W/n$1/writable/node.db" "$2"; }
# rândurile fără id (id-urile sunt ale fiecărei părți)
P() { q $1 "select group_concat(x,';') from (select barcode||','||customer||','||name||','||quantity x from marfa order by barcode,customer)"; }
C() { q $1 "select group_concat(x,';') from (select code||','||name||','||coalesce(pwd,'-') x from clienti order by code)"; }
sync2() { spark 4 cluster:twoway "$@"; }
MARFA="CREATE TABLE marfa (id INTEGER PRIMARY KEY AUTOINCREMENT, barcode VARCHAR(30) NOT NULL, customer VARCHAR(10) NOT NULL, name VARCHAR(50), quantity REAL NOT NULL DEFAULT 0, UNIQUE (barcode, customer))"
CLIENTI="CREATE TABLE clienti (id INTEGER PRIMARY KEY AUTOINCREMENT, code VARCHAR(10) NOT NULL, name VARCHAR(50), pwd VARCHAR(30))"

# setările se pun înainte de înscriere: altfel nodul își preia tabelele de la cluster
printf 'cluster.twoWayTables = "marfa:barcode+customer,clienti:code"\ncluster.twoWaySum = "marfa.quantity"\n' >> $W/n4/.env
r=$(op 4 join "$(J)"); check "intra in cluster" "echo '$r' | grep -q '\"ok\":true'"; [ $BAD = 0 ] || { echo "$r"; exit 1; }; visit 4; cron4
# baza aplicatiei nodului 4: datele ei exista inainte, plus o tabela care nu are nicio legatura
exe 4 "$MARFA; $CLIENTI; CREATE TABLE privata (id INTEGER PRIMARY KEY, x TEXT); INSERT INTO privata VALUES (1,'a-mea')"
exe 4 "INSERT INTO marfa (id,barcode,customer,name,quantity) VALUES (100,'111','A','surub',10),(101,'222','A','piulita',20); INSERT INTO clienti (id,code,name,pwd) VALUES (7,'A','Alfa','parola-mea')"
# pe cluster: o tabela de proba cu alte randuri, care trebuie inlocuite de ale nodului
exe 1 "$MARFA; INSERT INTO marfa (barcode,customer,name,quantity) VALUES ('999','Z','proba',1)"; ticks 3

echo "== doar trimitere (twoWayWrite oprit)"
sync2 >/dev/null; ticks 3; sync2 >/dev/null; ticks 2
check "datele nodului inlocuiesc pe cele de proba" "[ \"\$(P 1)\" = '111,A,surub,10.0;222,A,piulita,20.0' ] && [ \"\$(P 2)\" = \"\$(P 1)\" ]"
check "tabela lipsa e creata pe cluster; parola nu pleaca" "[ \"\$(C 1)\" = 'A,Alfa,-' ] && ! grep -aq parola-mea $W/n1/writable/node.db $W/n1/writable/node.db-wal 2>/dev/null"
exe 1 "UPDATE marfa SET name='surub M4' WHERE barcode='111'; INSERT INTO marfa (barcode,customer,name,quantity) VALUES ('333','A','saiba',5)"; ticks 2
out=$(sync2)
check "cu scrierea oprita nimic nu se schimba in baza nodului, doar se raporteaza" "[ \"\$(P 4)\" = '111,A,surub,10.0;222,A,piulita,20.0' ] && echo '$out' | grep -q 'would=2'"

echo "== in ambele sensuri"
printf 'cluster.twoWayWrite = true\n' >> $W/n4/.env; sync2 >/dev/null; ticks 2
check "ce s-a schimbat pe cluster ajunge pe nod; parola ramane" "[ \"\$(P 4)\" = '111,A,surub M4,10.0;222,A,piulita,20.0;333,A,saiba,5.0' ] && [ \"\$(C 4)\" = 'A,Alfa,parola-mea' ]"
exe 4 "UPDATE marfa SET quantity=quantity-2 WHERE barcode='111'"; exe 1 "UPDATE marfa SET quantity=quantity-3 WHERE barcode='111'"; ticks 2; sync2 >/dev/null; ticks 2
check "stoc scazut in ambele parti: diferentele se aduna" "[ \$(q 4 \"select cast(quantity as text) from marfa where barcode='111'\") = 5.0 ] && [ \$(q 1 \"select cast(quantity as text) from marfa where barcode='111'\") = 5.0 ]"
sync2 >/dev/null; ticks 2
check "a doua rulare nu mai aduna nimic" "[ \$(q 1 \"select cast(quantity as text) from marfa where barcode='111'\") = 5.0 ] && [ \"\$(P 4)\" = \"\$(P 1)\" ]"
# jobul periodic al nodului stă deoparte, altfel trimite între cele două modificări
kill $LOOP; sleep 12
exe 4 "UPDATE marfa SET name='al nodului' WHERE barcode='222'"; exe 1 "UPDATE marfa SET name='al clusterului' WHERE barcode='222'"; out=$(sync2); cron4; ticks 2
check "conflict: castiga nodul si se noteaza" "[ \"\$(q 1 \"select name from marfa where barcode='222'\")\" = 'al nodului' ] && [ \"\$(P 4)\" = \"\$(P 1)\" ] && echo '$out' | grep -q 'conflicts=1'"
exe 4 "INSERT INTO marfa (barcode,customer,name,quantity) VALUES ('444','A','de pe nod',1)"; exe 1 "INSERT INTO marfa (barcode,customer,name,quantity) VALUES ('555','A','din cluster',2)"; ticks 2; sync2 >/dev/null; ticks 2; sync2 >/dev/null; ticks 2
check "randuri noi din ambele parti, fiecare parte cu id-urile ei" "[ \"\$(P 4)\" = \"\$(P 1)\" ] && [ \$(q 4 'select count(*) from marfa') = 5 ] && [ \$(q 4 \"select id from marfa where barcode='111'\") = 100 ]"
exe 4 "UPDATE marfa SET barcode='112' WHERE barcode='111'"; sync2 >/dev/null; ticks 2
check "cheia schimbata e o redenumire, nu stergere si adaugare" "[ \"\$(P 4)\" = \"\$(P 1)\" ] && [ \$(q 4 \"select id from marfa where barcode='112'\") = 100 ] && [ \$(q 1 'select count(*) from marfa') = 5 ]"
exe 4 "DELETE FROM marfa WHERE barcode='333'"; exe 1 "DELETE FROM marfa WHERE barcode='444'"; ticks 2; sync2 >/dev/null; ticks 2
check "stergerile trec in ambele sensuri" "[ \"\$(P 4)\" = \"\$(P 1)\" ] && [ \$(q 4 'select count(*) from marfa') = 3 ]"

echo "== fara legatura"
for i in 1 2 3; do down $i; done
exe 4 "UPDATE marfa SET quantity=quantity-1 WHERE barcode='222'"; sync2 >/dev/null
check "nodul scrie si fara cluster" "[ \$(q 4 \"select cast(quantity as text) from marfa where barcode='222'\") = 19.0 ]"
up 1; up 2; up 3; ticks 6; sync2 >/dev/null; ticks 2
check "la revenire modificarea ajunge, o singura data" "[ \$(q 1 \"select cast(quantity as text) from marfa where barcode='222'\") = 19.0 ] && [ \$(q 4 \"select cast(quantity as text) from marfa where barcode='222'\") = 19.0 ]"

echo "== protectii"
exe 4 "INSERT INTO marfa (barcode,customer,name,quantity) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<60) SELECT 'm'||i,'A','x',1 FROM n"; sync2 >/dev/null; ticks 2
exe 4 "DELETE FROM marfa WHERE barcode LIKE 'm%'"; out=$(sync2); ticks 2
check "stergere in masa: retinuta" "[ \$(q 1 'select count(*) from marfa') = 63 ] && echo '$out' | grep -q 'held=60'"
sync2 --force >/dev/null; ticks 2
check "confirmata: aplicata" "[ \$(q 1 'select count(*) from marfa') = 3 ] && [ \"\$(P 4)\" = \"\$(P 1)\" ]"
check "tabela care nu tine de cluster ramane scriibila si neatinsa" "exe 4 \"UPDATE privata SET x='schimbata'\" && [ \$(q 4 \"select count(*) from sqlite_master where type='trigger' and tbl_name in ('marfa','clienti','privata')\") = 0 ] && ! q 1 'select 1 from privata' 2>/dev/null | grep -q 1"
echo "== un rand refuzat de primar"
exe 1 "INSERT INTO marfa (barcode,customer,name,quantity) VALUES ('900','A','ocupat',1)"
exe 4 "UPDATE marfa SET barcode='900' WHERE barcode='112'; UPDATE marfa SET name='trece totusi' WHERE barcode='222'"
out=$(sync2); ticks 2
check "redenumire spre o cheie ocupata: refuzata, restul trece" "[ \"\$(q 1 \"select name from marfa where barcode='222'\")\" = 'trece totusi' ] && [ \$(q 1 \"select count(*) from marfa where barcode='112'\") = 1 ] && echo '$out' | grep -q 'refused=1'"
exe 1 "DELETE FROM marfa WHERE barcode='900'"; ticks 2; sync2 >/dev/null; ticks 2; sync2 >/dev/null; ticks 2
check "cheia eliberata: redenumirea trece" "[ \"\$(P 4)\" = \"\$(P 1)\" ] && [ \$(q 1 \"select count(*) from marfa where barcode='900'\") = 1 ] && [ \$(q 1 \"select count(*) from marfa where barcode='112'\") = 0 ]"
# aplicația și-a redenumit tabelele cozii: migrările figurează ca rulate, tabelele nu există
exe 4 "DROP TABLE queue_jobs; DROP TABLE queue_jobs_failed"
spark 4 cluster:install >/dev/null
check "tabelele cozii sunt refacute chiar daca migrarile figureaza ca rulate" "[ \$(q 4 \"select count(*) from sqlite_master where type='table' and name in ('queue_jobs','queue_jobs_failed')\") = 2 ]"
echo "== verificarea primarului"
# o tabela a clusterului pe care nodul in ambele sensuri nu o are deloc
exe 1 "CREATE TABLE doar_cluster (id INTEGER PRIMARY KEY, x TEXT)"; ticks 3
out=$(control 1 verify); ticks 2
check "tabela pe care nodul nu o are nu il declara diferit" "echo '$out' | grep -q 'n4: same' && ! echo '$out' | grep -q 'n4: DIFFERENT'"
inainte="$(P 4)|$(C 4)"
control 4 resync >/dev/null; ticks 6; visit 4; ticks 4
check "resync pe nodul in ambele sensuri nu ii atinge datele" "[ \"\$(P 4)|\$(C 4)\" = \"$inainte\" ] && [ \$(q 4 'select count(*) from privata') = 1 ] && control 4 status | grep -q sync=ok"
check "fara erori in jurnale" "! grep -hE '^(CRITICAL|ERROR)' $W/n[1234]/writable/logs/*.log | grep -vE 'no such table: cluster_|read-only|replica|two-way synchronisation|two-way: cannot write|UNIQUE constraint'"
echo "trecute: $OK, picate: $BAD"
