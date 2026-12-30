#!/bin/bash
# Consistență: replică rămasă în urmă, primar restaurat din backup, sume de control,
# jurnal limitat și copie completă. Utilizare: consistency.sh <dir> (vezi cluster.sh).
source "$(dirname "$0")/lib.sh"
for i in 1 2 3; do echo 'cluster.localPaths = "list"' >> $W/n$i/.env; done
trap 'for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done; sed -i "/^cluster.localPaths/d;/^cluster.logKeep/d;/^cluster.snapshotChunk/d" $W/n*/.env' EXIT
add() { req -d name=$2 $(U $1)/add >/dev/null; }

echo "== replica ramasa in urma"
reset; add 1 unu
check "citirea locala pe o replica la zi" "req $(U 3)/list | grep -q unu"
sql 1 "UPDATE cluster_peers SET url='http://127.0.0.1:1/' WHERE name='n3'"
add 1 doi; sleep 5
check "replica fara noutati nu serveste date vechi" "req $(U 3)/list | grep -q doi"
down 1; down 2
check "fara primar, o replica intreaga raspunde totusi" "[ \$(code $(U 3)/list) = 200 ]"
up 1; up 2
sql 1 "UPDATE cluster_peers SET url='http://127.0.0.1:8103/' WHERE name='n3'"; ticks 4

echo "== nod blocat"
reset; kill -STOP -- -${PID[3]}; add 1 primul
check "dupa prima, scrierile nu mai asteapta nodul blocat" "[ \$(curl -s -m 40 -o /dev/null -w '%{http_code} %{time_total}' -d name=repede $(U 1)/add | awk '\$1==200 && \$2<2' | wc -l) = 1 ]"
kill -CONT -- -${PID[3]}; ticks 3
check "nodul deblocat ajunge la zi" "same 1 2 3"

echo "== primar restaurat din backup"
reset; add 1 a1; add 1 a2
cp $W/n1/writable/node.db $W/backup.db
add 1 pierdut1; add 1 pierdut2
down 1; cp $W/backup.db $W/n1/writable/node.db; up 1
ticks 2
for k in 1 2 3 4; do add 1 nou$k; done; ticks 4
check "divergenta semnalata, nu ascunsa" "control 1 status | grep -qi diverged"
check "replica divergenta nu serveste datele ei" "! req $(U 2)/list | grep -q pierdut1"
control 2 resync >/dev/null; control 3 resync >/dev/null; ticks 6
check "dupa resincronizare toate sunt identice" "same 1 2 3 && add 1 dupa && same 1 2 3"

echo "== sume de control"
reset; add 1 unu; add 1 doi
check "date identice: raport curat" "[ \$(control 1 verify | grep -c ': same') = 2 ]"
sql 3 "UPDATE products SET name='stricat' WHERE name='unu'"
check "rand modificat direct in baza unei replici: gasit" "control 1 verify | grep -q 'n3: DIFFERENT'"
check "replica respectiva e scoasa din servire" "control 3 status | grep -q sync=broken && ! req $(U 3)/list | grep -q stricat"
check "scrierile merg cu cealalta replica" "[ \"\$(req -d name=trei $(U 1)/add)\" = n1 ]"
control 3 resync >/dev/null; ticks 4
check "resincronizarea o repara" "control 3 status | grep -q sync=ok && same 1 2 3"
check "jurnalul inlocuit e salvat pe disc" "ls $W/n3/writable/cluster/discarded-* >/dev/null"
sql 1 "UPDATE products SET name='primar-stricat' WHERE name='doi'"
check "primarul diferit de majoritate: doar raportat" "control 1 verify | grep -q 'differs from the majority' && control 2 status | grep -q sync=ok"

echo "== jurnal limitat si copie completa"
for i in 1 2 3; do echo 'cluster.logKeep = 5' >> $W/n$i/.env; echo 'cluster.snapshotChunk = 300' >> $W/n$i/.env; done
reset; add 1 inainte; down 3
for k in $(seq 1 12); do add 1 r$k; done
ticks 2
check "jurnalul e scurtat" "[ \$(q 1 'select count(*) from cluster_log') -le 5 ]"
up 3; ticks 6
check "replica ramasa mult in urma primeste automat copia" "same 1 2 3 && control 3 status | grep -q sync=ok"
down 3; rm -f $W/n3/writable/node.db; rm -rf $W/n3/writable/cluster; up 3; control 3 install >/dev/null; ticks 8
check "nod reinstalat de la zero: copie completa" "same 1 2 3"
add 1 dupa-copie
check "replicarea continua dupa copie" "same 1 2 3"
down 1; ticks 14; [ $(role 2) = primary ] && P=2 || P=3
check "failover cu jurnal scurtat" "[ \$(primaries) = 1 ] && [ \"\$(req -d name=failover $(U $P)/add)\" = n$P ]"
up 1; ticks 6
check "fostul primar revine si ajunge la zi" "[ $(role 1) = replica ] && same 1 2 3"
echo "trecute: $OK, picate: $BAD"
