#!/bin/bash
# Partitie de retea, linie de comanda si login in pagina de control.
# Utilizare: partition.sh <dir>. <dir>/n1..n3 = aplicatii CI4 dupa shield:setup si
# cluster:setup, cu demo-ul din app/, tabela products si temporizari scurte in .env
# (lease 4, electionTimeout 7, heartbeat 2, tickInterval 0, maxForwards 2).
# Cu SQLite: busyTimeout si foreignKeys trebuie puse in Config/Database.php.
W=$(cd "$1" && pwd); E=$(cd "$(dirname "$0")" && pwd); declare -A PID; OK=0; BAD=0
KEY=test-cluster-key-0123456789abcdef0123456789
TK=$(php -r "echo substr(hash_hmac('sha256','tick','$KEY'),0,32);")
U() { echo "http://127.0.0.1:810$1"; }
up()   { (cd "$W/n$1" && PHP_CLI_SERVER_WORKERS=6 exec setsid php -S 127.0.0.1:810$1 -t public >> "$W/s$1.log" 2>&1) & PID[$1]=$!; sleep 0.8; }
down() { kill -- -"${PID[$1]}" 2>/dev/null; wait "${PID[$1]}" 2>/dev/null; unset "PID[$1]"; sleep 0.3; }
trap 'for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done' EXIT
req() { curl -s -m 40 "$@"; }
code() { req -o /dev/null -w '%{http_code}' "$@"; }
control() { local n=$1 a=$2; shift 2; req -d key=$KEY -d action=$a "$@" "$(U $n)/cluster/control"; }
tick() { for i in "${!PID[@]}"; do req "$(U $i)/cluster/tick?key=$TK" >/dev/null; done; }
ticks() { for _ in $(seq $1); do tick; sleep 1; done; }
state() { control $1 status | grep -o 'node=.*head=[0-9]*'; }
role() { state $1 | grep -o 'role=[a-z]*' | cut -d= -f2; }
primaries() { for i in "${!PID[@]}"; do role $i; done | grep -c primary; }
fp() { php "$E/dump.php" "$W/n$1/writable/node.db"; }
same() { local a; a=$(fp $1); shift; for i in "$@"; do [ "$(fp $i)" = "$a" ] || return 1; done; }
login() { rm -f "$W/jar$2"; req -c "$W/jar$2" -b "$W/jar$2" -o /dev/null -d "email=$3" -d 'password=Test-only-Pa55-xyz!' -d remember=1 "$(U $1)/login"; }
me() { req -c "$W/jar$2" -b "$W/jar$2" "$(U $1)/me"; }
check() { if eval "$2"; then OK=$((OK+1)); echo "ok   $1"; else BAD=$((BAD+1)); echo "FAIL $1"; fi; }

for i in 1 2 3; do rm -f "$W/n$i/writable/node.db" "$W/n$i"/writable/logs/*.log "$W/n$i"/writable/cache/*cluster* "$W/n$i"/writable/session/ci_*; up $i; done
for i in 1 2 3; do control $i install >/dev/null; done
ticks 2
control 1 admin -d email=admin@example.com -d 'password=Test-only-Pa55-xyz!' >/dev/null
spark() { (cd "$W/n$1" && php spark "${@:2}" 2>&1); }
sql() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->exec($argv[2]);' "$W/n$1/writable/node.db" "$2"; }
cut_n1() { sql 1 "UPDATE cluster_peers SET url='http://127.0.0.1:1/'"; for i in 2 3; do sql $i "UPDATE cluster_peers SET url='http://127.0.0.1:1/' WHERE name='n1'"; done; }
heal() { sql 1 "UPDATE cluster_peers SET url='http://127.0.0.1:810'||substr(name,2)||'/'"; for i in 2 3; do sql $i "UPDATE cluster_peers SET url='http://127.0.0.1:8101/' WHERE name='n1'"; done; }

rm -f "$W/jarS"; login 1 S admin@example.com
check "pagina de control cu sesiune Shield (fara cheie)" "req -b $W/jarS $(U 1)/cluster/control | grep -q '<h1>Cluster'"
for i in 1 2 3; do echo "cluster.controlByKey = false" >> $W/n$i/.env; done
check "controlByKey=false: admin logat are acces, anonim nu" "[ \$(code -b $W/jarS $(U 1)/cluster/control) = 200 ] && [ \$(code $(U 1)/cluster/control) = 403 ]"
for i in 1 2 3; do sed -i '/^cluster.controlByKey/d' $W/n$i/.env; done
check "spark cluster:status" "spark 1 cluster:status | grep -q 'role=primary'"
check "spark tasks:run ruleaza ciclul si coada" "spark 1 tasks:run | grep -q 'cluster-worker' && sleep 0.3"

cut_n1
check "n1 izolat: nu confirma" "[ \$(code -d name=nesigur $(U 1)/add) = 503 ]"
ticks 14
check "majoritatea alege alt primar" "[ \$( (role 2; role 3) | grep -c primary) = 1 ]"
[ $(role 2) = primary ] && P=2 || P=3
check "n1 izolat refuza scrieri" "[ \$(code -d name=split $(U 1)/add) = 503 ] && ! req $(U 1)/list | grep -q split"
check "majoritatea accepta scrieri" "[ \"\$(req -d name=majoritar $(U $P)/add)\" = n$P ]"
heal; ticks 4
check "dupa refacere n1 devine replica" "[ \$(role 1) = replica ]"
if ! same 1 $P; then echo "   n1 are o scriere neconfirmata (divergent), resincronizez"; control 1 resync >/dev/null; ticks 4; fi
check "toate identice la final" "same 1 2 3"
echo "trecute: $OK, picate: $BAD"
