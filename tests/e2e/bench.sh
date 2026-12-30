#!/bin/bash
# Măsurători pe 3 noduri locale. Utilizare: bench.sh <dir> (vezi cluster.sh).
source "$(dirname "$0")/lib.sh"
avg() { local t=0 i; for i in $(seq $2); do t=$(echo "$t + $(curl -s -m 40 -o /dev/null -w '%{time_total}' -d name=b$i-$RANDOM $(U $1)/add)" | bc); done; echo "$(echo "scale=0; $t * 1000 / $2" | bc) ms"; }
now() { date +%s%N; }
ms() { echo "$(( ($(now) - $1) / 1000000 )) ms"; }

reset
echo "scriere, 3 noduri:                 $(avg 1 40)"

python3 "$E/delay.py" 8112 8102 0.15 & D2=$!; python3 "$E/delay.py" 8113 8103 0.15 & D3=$!; sleep 0.5
sql 1 "UPDATE cluster_peers SET url='http://127.0.0.1:81'||(10+substr(name,2))||'/'"
echo "scriere, 150 ms până la replici:   $(avg 1 15)"
kill $D2 $D3
sql 1 "UPDATE cluster_peers SET url='http://127.0.0.1:810'||substr(name,2)||'/'"; ticks 2

kill -STOP -- -${PID[3]}
echo "scriere, un nod blocat:            $(avg 1 5)"
kill -CONT -- -${PID[3]}; ticks 3

# 3000 de rânduri existente
down 3
for i in 1 2; do sql $i "WITH RECURSIVE r(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM r WHERE n<3000) INSERT INTO products(name,price) SELECT 'vechi'||n, 1 FROM r"; done
s=$(now); control 1 seed >/dev/null; req "$(U 1)/cluster/tick?key=$TK" >/dev/null; echo "înregistrare date existente:       $(ms $s), $(q 1 'select count(*) from cluster_log') intrări în jurnal"
ticks 3
rm -f $W/n3/writable/node.db; rm -rf $W/n3/writable/cluster; up 3; control 3 install >/dev/null
s=$(now); for i in $(seq 40); do tick; [ "$(q 3 'select count(*) from products' 2>/dev/null)" = "$(q 1 'select count(*) from products')" ] && break; sleep 0.2; done
echo "nod nou adus la zi:                $(ms $s)"
same 1 2 3 && echo "date identice: da" || echo "date identice: NU"
