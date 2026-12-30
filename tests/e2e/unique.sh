#!/bin/bash
# Utilizare: unique.sh <dir>. Valori unice care trec de la un rând la altul: replicile
# aplică rândurile pe rând și nu au voie să se oprească la o valoare încă ocupată.
source "$(dirname "$0")/lib.sh" "$1"
raw() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->enableExceptions(true); $d->exec("PRAGMA foreign_keys=ON"); $d->exec($argv[2]);' "$W/n$1/writable/node.db" "$2"; }
wait_same() { for _ in $(seq ${1:-10}); do tick; sleep 1; same 1 2 3 && return 0; done; return 1; }
codes() { q $1 "select group_concat(id || code, ' ') from (select id, code from slots order by id)"; }

reset
raw 1 "CREATE TABLE slots (id INTEGER PRIMARY KEY, code TEXT UNIQUE, zone INTEGER, pos INTEGER, UNIQUE (zone, pos))"
raw 1 "INSERT INTO slots VALUES (1,'a',1,1),(2,'b',1,2),(3,'c',1,3),(4,NULL,NULL,1),(5,NULL,NULL,1)"
wait_same
check "tabela cu chei unice, ajunsa pe replici" "same 1 2 3 && [ \$(q 2 'select count(*) from slots') = 5 ]"
raw 1 "BEGIN; UPDATE slots SET code='t' WHERE id=1; UPDATE slots SET code='a' WHERE id=2; UPDATE slots SET code='b' WHERE id=1; COMMIT"
wait_same
check "doua randuri isi schimba valorile intre ele ($(codes 2))" "same 1 2 3 && [ \"\$(codes 3)\" = '1b 2a 3c' ]"
raw 1 "BEGIN; UPDATE slots SET pos=pos+10 WHERE zone=1; UPDATE slots SET pos=CASE pos WHEN 11 THEN 2 WHEN 12 THEN 3 ELSE 1 END WHERE zone=1; COMMIT"
wait_same
check "rotire intr-o cheie unica pe doua coloane" "same 1 2 3 && [ \$(q 3 'select pos from slots where id=3') = 1 ]"
raw 1 "BEGIN; DELETE FROM slots WHERE id=3; INSERT INTO slots VALUES (0,'c',1,1); COMMIT"
wait_same
check "valoarea unui rand sters, luata de unul nou" "same 1 2 3 && [ \$(q 2 \"select id from slots where code='c'\") = 0 ]"
check "valorile goale nu se incurca intre ele" "[ \$(q 2 'select count(*) from slots where code is null') = 2 ]"
check "replicile sunt la zi" "control 2 status | grep -q sync=ok && control 3 status | grep -q sync=ok"
echo "trecute: $OK, picate: $BAD"
