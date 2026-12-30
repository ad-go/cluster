#!/bin/bash
# Un nod în spatele unui NAT care nu urmează tot: natExcludeTables, natExcludeWritable.
# Utilizare: nat_exclude.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/nat_prepare.sh" "$1"
exe() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(8000); $d->exec($argv[2]) or exit(1);' "$W/n$1/writable/node.db" "$2"; }
p() { q $1 "select count(*)||group_concat(id||name) from products"; }
same4() { [ -n "$(p 1)" ] && [ "$(p 1)" = "$(p 2)" ] && [ "$(p 1)" = "$(p 4)" ]; }
n() { q 2>/dev/null $1 "select count(*) from istoric"; }
files() { for i in 1 2 3 4; do printf '\ncluster.files = true\ncluster.filePaths = "writable/uploads,writable/orders"\n' >> $W/n$i/.env; done; }
mk() { mkdir -p $(dirname $W/n$1/writable/$2); echo "$3" > $W/n$1/writable/$2; }

files
exe 1 "CREATE TABLE istoric (id INTEGER PRIMARY KEY, txt VARCHAR(50)); INSERT INTO istoric VALUES (1,'secret-unu'),(2,'secret-doi')"
mk 1 uploads/a.txt unu; mk 1 orders/2024/x.txt comanda; mk 1 uploads/tmp/t.txt temporar; mk 4 orders/ramane.txt local
printf 'cluster.natExcludeTables = "istoric"\ncluster.natExcludeWritable = "orders, writable/uploads/tmp/"\n' >> $W/n4/.env
ticks 3; req -d name=inainte $(U 1)/add >/dev/null
r=$(op 4 join "$(J)"); check "intra in cluster" "echo '$r' | grep -q '\"ok\":true'"; [ $BAD = 0 ] || { echo "$r"; exit 1; }; visit 4; cron4

echo "== tabele"
check "copia completa: tabela exista, dar goala; restul la zi" "until_ok 40 'same4' && [ \$(n 4) = 0 ] && [ \$(n 2) = 2 ]"
exe 1 "INSERT INTO istoric VALUES (3,'secret-trei')"; req -d name=dupa $(U 1)/add >/dev/null
check "scrierile din ea nu ajung, celelalte da" "until_ok 15 'tick; same4' && [ \$(n 2) = 3 ] && [ \$(n 4) = 0 ]"
check "randurile nici nu sunt trimise nodului" "! grep -aq secret- $W/n4/writable/node.db $W/n4/writable/node.db-wal 2>/dev/null; [ \$(q 4 \"select count(*) from cluster_log where payload like '%secret-%'\") = 0 ] && [ \$(q 1 \"select count(*) from cluster_log where payload like '%secret-%'\") -gt 0 ]"
exe 4 "INSERT INTO istoric VALUES (50,'doar-aici')"
check "nodul poate scrie in ea, celelalte raman blocate" "[ \$(n 4) = 1 ] && ! exe 4 \"UPDATE products SET name='x'\" 2>/dev/null"
exe 1 "ALTER TABLE istoric ADD COLUMN nota VARCHAR(20)"
check "o coloana noua apare si acolo, datele lui raman" "until_ok 15 'tick; [ \"\$(q 4 \"select count(*) from pragma_table_info(\\\"istoric\\\") where name=\\\"nota\\\"\")\" = 1 ]' && [ \$(q 4 'select txt from istoric') = doar-aici ]"
control 1 verify >/dev/null; ticks 3
check "comparatia datelor nu il scoate din serviciu" "until_ok 10 'st 4 | grep -q \"\\\"sync\\\":\\\"ok\\\"\"' && ! grep -h 'n4: DIFFERENT' $W/n1/writable/logs/*.log"
r=$(op 1 check)
check "verificarea arata ce e exclus, fara eroare la tabele" "echo '$r' | grep -q '\"check\":\"excluded\",\"ok\":true,\"detail\":\"istoric' && echo '$r' | grep -q '\"check\":\"same.tables\",\"ok\":true'"
exe 1 "INSERT INTO istoric VALUES (4,'secret-patru',NULL)"; ticks 1
sed -i 's/^cluster.natExcludeTables.*/cluster.natExcludeTables = "nu_exista"/' $W/n4/.env
check "scoasa din lista: nodul ia singur tot ce lipsea" "until_ok 50 'tick; [ \$(n 4) = 4 ] && same 1 4' && [ \$(q 4 'select count(*) from istoric where id=50') = 0 ]"
check "un nume gresit este semnalat" "until_ok 12 'op 1 check | grep -q \"no such table: nu_exista\"'"

echo "== subdirectoare din writable"
check "restul fisierelor ajung" "until_ok 20 'tick; [ -e $W/n4/writable/uploads/a.txt ]' && [ -e $W/n2/writable/orders/2024/x.txt ]"
check "cele excluse nu, iar ce avea nodul in ele ramane" "[ ! -e $W/n4/writable/orders/2024/x.txt ] && [ ! -e $W/n4/writable/uploads/tmp/t.txt ] && [ \$(cat $W/n4/writable/orders/ramane.txt) = local ]"
fs() { control 4 status | grep -o 'files: .*'; }
check "fisierele sunt socotite la zi, nu mereu in urma" "until_ok 15 'tick; fs | grep -q \"files: ok\"'"
sed -i '/^cluster.natExcludeWritable/d' $W/n4/.env
check "scoase din lista: ajung si ele" "until_ok 30 'tick; [ -e $W/n4/writable/orders/2024/x.txt ] && [ -e $W/n4/writable/uploads/tmp/t.txt ]'"
echo "== doar ce e trecut (natInclude*)"
sed -i '/^cluster.natExclude/d' $W/n4/.env; printf 'cluster.natIncludeTables = "products"\ncluster.natIncludeWritable = "orders"\n' >> $W/n4/.env
ticks 5
exe 1 "INSERT INTO istoric VALUES (5,'secret-cinci',NULL)"; exe 1 "CREATE TABLE nou (id INTEGER PRIMARY KEY, txt VARCHAR(50))"; exe 1 "INSERT INTO nou VALUES (1,'ascuns-unu')"
req -d name=include $(U 1)/add >/dev/null
check "doar tabela trecuta primeste randuri" "until_ok 25 'tick; same4' && [ \$(n 4) = 4 ]"
check "tabela noua exista, goala; randurile ei nu ajung" "until_ok 20 'tick; [ \"\$(q 4 \"select count(*) from nou\" 2>/dev/null)\" = 0 ]' && [ \$(q 2 'select count(*) from nou') = 1 ] && ! grep -aq -e secret-cinci -e ascuns-unu $W/n4/writable/node.db $W/n4/writable/node.db-wal 2>/dev/null"
mk 1 orders/2025/y.txt doua; mk 1 uploads/b.txt nu; ticks 8
check "din writable doar folderul trecut" "until_ok 20 'tick; [ -e $W/n4/writable/orders/2025/y.txt ]' && [ ! -e $W/n4/writable/uploads/b.txt ] && [ -e $W/n2/writable/uploads/b.txt ] && until_ok 15 'tick; fs | grep -q \"files: ok\"'"
printf 'cluster.natExcludeTables = "nu"\n' >> $W/n4/.env
check "cu natExcludeTables, natIncludeTables e ignorata" "until_ok 50 'tick; [ \$(n 4) = \$(n 1) ] && [ \"\$(q 4 \"select count(*) from nou\")\" = 1 ]'"
check "fara erori in jurnale" "! grep -hE '^(CRITICAL|ERROR)' $W/n[124]/writable/logs/*.log | grep -vE 'no such table: cluster_|read-only|replica'"
echo "trecute: $OK, picate: $BAD"
