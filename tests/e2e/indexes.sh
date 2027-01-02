#!/bin/bash
# Utilizare: indexes.sh <dir>. Un index adăugat sau șters singur ajunge pe replici fără retrimiterea
# rândurilor; o replică stricată nu își schimbă tabelele după un istoric pe care nu îl urmează.
source "$(dirname "$0")/lib.sh" "$1"
raw() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->enableExceptions(true); $d->exec($argv[2]);' "$W/n$1/writable/node.db" "$2"; }
settle() { for _ in $(seq 15); do tick; sleep 1; same 1 2 3 && return 0; done; return 1; }
idx() { q $1 "select coalesce(group_concat(name, ','), '') from (select name from sqlite_master where type='index' and tbl_name='products' and sql like 'CREATE%' order by name)"; }
wait_idx() { for _ in $(seq 20); do tick; sleep 1; [ "$(idx 2)/$(idx 3)" = "$(idx 1)/$(idx 1)" ] && return 0; done; return 1; }
ops() { q 1 "select count(*) from cluster_log where tbl='products' and op='$1'"; }
clean() { sed -i '/^cluster.structureCheck/d' $W/n*/.env; }
trap 'clean; for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done' EXIT
clean; for i in 1 2 3; do echo 'cluster.structureCheck = 1' >> $W/n$i/.env; done
reset
for k in 1 2 3 4; do req -o /dev/null -d name=p$k $(U 1)/add; done; settle
defines=$(ops define); rows=$(ops u)
raw 1 "CREATE INDEX ix_price ON products(price)"
check "index nou pe replici" "wait_idx && [[ \$(idx 2) == *ix_price* ]]"
check "fara retrimiterea tabelei" "[ $(ops define) = $defines ] && [ \$(ops u) = $rows ]"
raw 1 "DROP INDEX ix_price"
check "index sters pe replici" "wait_idx && [[ \$(idx 2) != *ix_price* ]]"
raw 1 "CREATE UNIQUE INDEX ux_name ON products(name)"
check "index unic pe replici, datele la fel" "wait_idx && settle && [[ \$(idx 3) == *ux_name* ]]"
# n3 stricata: primarul sterge o tabela, n3 o pastreaza pentru cercetare
raw 1 "CREATE TABLE evidence (id INTEGER PRIMARY KEY, what TEXT)"; sleep 2; ticks 3
raw 1 "INSERT INTO evidence (what) VALUES ('x')"; req -o /dev/null -d name=p5 $(U 1)/add; settle
check "tabela noua pe toate" "[ \$(q 3 'select count(*) from evidence') = 1 ]"
sed -i '/^cluster.autoResync/d' $W/n3/.env; echo 'cluster.autoResync = false' >> $W/n3/.env
sql 3 "UPDATE cluster_state SET sync='broken'"
raw 1 "DROP TABLE evidence"; sleep 2; ticks 4
check "replica buna sterge tabela" "[ \$(q 2 \"select count(*) from sqlite_master where name='evidence'\") = 0 ]"
check "replica stricata o pastreaza" "[ \$(q 3 \"select count(*) from sqlite_master where name='evidence'\") = 1 ]"
sed -i '/^cluster.autoResync/d' $W/n3/.env
echo "trecute: $OK, picate: $BAD"
