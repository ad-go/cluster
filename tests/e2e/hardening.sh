#!/bin/bash
# Robustețe: filtru CSRF global, joburi blocate, lucru în porții, promovări simultane,
# resincronizare automată, nod blocat, loturi mici, pagina de control.
# Utilizare: hardening.sh <dir> [secțiune...]   (vezi cluster.sh pentru pregătire)
source "$(dirname "$0")/lib.sh"
KEYS='spread\|timeout\|jobBudget\|loadRows\|logKeep\|batchBytes\|snapshotChunk\|localPaths'
clean() { sed -i "/^cluster\.\($KEYS\)/d" $W/n*/.env; sed -i "77s|^\( *\)'csrf',|\1// 'csrf',|" $W/n2/app/Config/Filters.php; }
trap 'for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done; clean' EXIT
ENV() { for i in 1 2 3; do echo "cluster.$1" >> $W/n$i/.env; done; }
add() { req -d name=$2 $(U $1)/add >/dev/null; }
jobs() { q $1 "select count(*) from queue_jobs where payload like '%$2%'"; }

s_csrf() {
  echo "== filtru csrf global in aplicatie"
  reset; down 2; sed -i "77s|// 'csrf',|'csrf',|" $W/n2/app/Config/Filters.php; up 2
  add 1 a1; ticks 2
  check "replicarea trece de filtrul CSRF" "same 1 2 3"
  down 2; clean; up 2
}
s_stuck() {
  echo "== job ramas rezervat"
  reset; spark 3 cluster:queue resync >/dev/null
  sql 3 "UPDATE queue_jobs SET status=1, available_at=available_at-1000 WHERE queue='cluster'"
  ticks 4
  check "jobul intrerupt e reluat si terminat" "[ \$(jobs 3 cluster-resync) = 0 ] && same 1 2 3"
}
s_hung() {
  echo "== nod blocat"
  reset; kill -STOP -- -${PID[3]}
  check "nici prima scriere nu asteapta nodul blocat" "[ \$(curl -s -m 40 -o /dev/null -w '%{http_code} %{time_total}' -d name=repede $(U 1)/add | awk '\$1==200 && \$2<2' | wc -l) = 1 ]"
  kill -CONT -- -${PID[3]}; ticks 3
  check "nodul deblocat ajunge la zi" "same 1 2 3"
}
s_portions() {
  echo "== date existente si copie completa, in portii"
  ENV 'jobBudget = 1'; ENV 'logKeep = 5'; ENV 'snapshotChunk = 20000'; ENV 'loadRows = 400'
  reset; down 3
  for i in 1 2; do sql $i "WITH RECURSIVE r(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM r WHERE n<20000) INSERT INTO products(name,price) SELECT 'vechi'||n, 1 FROM r"; done
  control 1 seed >/dev/null; req "$(U 1)/cluster/tick?key=$TK" >/dev/null
  n=$(q 1 'select head from cluster_state')
  check "dupa un tick inregistrarea datelor existente a inceput ($n din 20000)" "[ $n -gt 0 ]"
  for _ in $(seq 60); do tick; [ "$(q 1 'select count(*) from cluster_changes')" = 0 ] && same 1 2 && break; done
  check "toate datele existente ajung in jurnal si pe replica" "[ \$(q 1 'select head from cluster_state') -ge 20000 ] && same 1 2"
  rm -f $W/n3/writable/node.db; rm -rf $W/n3/writable/cluster; up 3; control 3 install >/dev/null
  ticks 3; down 3; up 3
  for _ in $(seq 60); do tick; control 3 status | grep -q sync=ok && same 1 3 && break; done
  check "copia completa continua dupa repornirea nodului" "same 1 2 3 && control 3 status | grep -q sync=ok"
  sql 3 "DELETE FROM products WHERE id % 2 = 0"; sql 3 "UPDATE cluster_state SET sync='loading', load_pos=0, head=0"
  check "nod cu incarcare neterminata nu serveste si nu candideaza" "control 3 promote | grep -q copied"
  for _ in $(seq 60); do tick; control 3 status | grep -q sync=ok && break; done
  check "incarcare intrerupta fara fisier: reluata de la zero" "same 1 2 3"
  clean
}
s_batch() {
  echo "== loturi limitate in octeti"
  ENV 'batchBytes = 300'
  reset; down 3; for k in $(seq 12); do add 1 lot$k; done; up 3; ticks 4
  check "replica ramasa in urma primeste totul in loturi mici" "same 1 2 3"
  clean
}
s_promote() {
  echo "== promovari manuale simultane"
  reset; add 1 inainte; down 1
  control 2 promote >/dev/null & a=$!; control 3 promote >/dev/null & b=$!; wait $a $b
  e2=$(state 2 | grep -o 'epoch=[0-9]*'); e3=$(state 3 | grep -o 'epoch=[0-9]*')
  check "niciodata doi primari ($(role 2) $e2, $(role 3) $e3)" "[ \$(primaries) -le 1 ]"
  ticks 14; [ "$(role 2)" = primary ] && P=2 || P=3
  check "apoi exact un primar, care scrie" "[ \$(primaries) = 1 ] && [ \"\$(req -d name=dupa $(U $P)/add)\" = n$P ] && same 2 3"
  reset; down 1; control 2 promote >/dev/null
  check "promovare manuala prin vot" "[ $(role 2) = primary ] && [ \"\$(req -d name=manual $(U 2)/add)\" = n2 ]"
}
s_auto() {
  echo "== fost primar cu scriere neconfirmata"
  reset; add 1 comun; down 2; down 3
  check "scriere fara majoritate: 503" "[ \$(code -d name=neconfirmat $(U 1)/add) = 503 ]"
  down 1; up 2; up 3; ticks 14; [ "$(role 2)" = primary ] && P=2 || P=3
  add $P nou; up 1
  for _ in $(seq 30); do tick; control 1 status | grep -q sync=ok && same 1 $P && break; sleep 0.5; done
  check "se resincronizeaza singur" "same 1 2 3 && control 1 status | grep -q 'role=replica sync=ok'"
  check "jurnalul lui vechi e salvat pe disc" "grep -q neconfirmat $W/n1/writable/cluster/discarded-*"
}
s_misc() {
  echo "== cookie dupa scriere, sanatate, chei gresite"
  reset
  check "o scriere seteaza cookie-ul de citire de la primar" "req -i -d name=c1 $(U 2)/add | grep -qi '^set-cookie: cluster_rw='"
  check "nod sanatos: 200" "[ \$(code $(U 1)/cluster/health) = 200 ] && [ \$(code $(U 2)/cluster/health) = 200 ]"
  down 2; down 3; sleep 5
  check "primar fara majoritate: 503" "[ \$(code $(U 1)/cluster/health) = 503 ]"
  for _ in $(seq 8); do c=$(curl -s -m 20 -o /dev/null -w '%{http_code} %{time_total}' -d key=gresit -d action=status $(U 1)/cluster/control); done
  check "chei gresite repetate: 429 imediat ($c)" "echo $c | awk '\$1==429 && \$2<1' | grep -q ."
}
s_spread() {
  echo "== spread cu un nod blocat"
  ENV 'spread = true'; ENV 'localPaths = "list"'; ENV 'timeout = 2'
  reset; add 1 s1; ticks 2; kill -STOP -- -${PID[3]}
  c=$(for _ in $(seq 8); do code $(U 1)/list; echo; done | sort | uniq -c | tr -s ' \n' ' ')
  check "citirile raman 200 cand nodul ales nu raspunde ($c)" "[ \"\$(echo $c)\" = '8 200' ]"
  kill -CONT -- -${PID[3]}; clean
}
[ $# -gt 1 ] && S="${*:2}" || S="csrf stuck hung portions batch promote auto spread misc"
for s in $S; do s_$s; done
echo "trecute: $OK, picate: $BAD"
