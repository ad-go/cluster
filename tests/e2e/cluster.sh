#!/bin/bash
# Utilizare: cluster.sh <dir>. <dir>/n1..n3 = aplicatii CI4 dupa shield:setup si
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
for i in 1 2 3; do control $i install | grep -E 'rror|Exception'; done
ticks 2
check "instalare web: un primar, doua replici" "[ $(role 1)$(role 2)$(role 3) = primaryreplicareplica ]"
check "cheie gresita respinsa" "[ \$(code -d key=rau -d action=status $(U 1)/cluster/control) = 403 ]"
check "tick fara token respins" "[ \$(code '$(U 1)/cluster/tick') = 401 ]"
check "tick cu token Bearer (Shield)" "[ \$(code -H 'Authorization: Bearer $TK' $(U 1)/cluster/tick) = 200 ]"
check "API fara token respins" "[ \$(code $(U 1)/cluster/api/status) = 401 ]"
check "cerere nod nesemnata respinsa" "[ \$(code -d '{}' $(U 1)/cluster/apply) = 401 ]"
check "semnatura falsa respinsa" "[ \$(code -H 'X-Cluster-Signature: CLUSTER-HMAC-SHA256 n2:$(printf '0%.0s' {1..64})' -d '{}' $(U 1)/cluster/apply) = 401 ]"

control 2 admin -d email=x@example.com -d password=prea-scurta >/dev/null
control 1 admin -d email=admin@example.com -d 'password=Test-only-Pa55-xyz!' | grep -E 'rror|created|creat'
check "administrator replicat pe toate nodurile" "same 1 2 3 && php $E/dump.php $W/n3/writable/node.db full | grep -q superadmin"

API=$(control 1 token -d email=admin@example.com | grep -oE '^[a-f0-9]{40,}' | head -1)
check "API cu token Shield al administratorului" "req -H 'Authorization: Bearer $API' $(U 1)/cluster/api/status | grep -qE '\"role\": ?\"primary\"'"
check "tokenul replicat merge si pe replica" "req -H 'Authorization: Bearer $API' $(U 2)/cluster/api/status | grep -qE '\"role\": ?\"replica\"'"
check "scriere prin replica confirmata si replicata" "[ \"\$(req -d name=mere $(U 2)/add)\" = n1 ] && same 1 2 3"
check "upload multipart prin proxy" "[ \"\$(echo -n continut > $W/doc.txt; req -F name=pere -F doc=@$W/doc.txt $(U 3)/add)\" = 'n1 file=continut' ]"
UID2=$(req -d name=ion $(U 3)/adduser | cut -d' ' -f2)
check "cont Shield nou (identitate, grupuri, permisiuni) replicat" "same 1 2 3 && php $E/dump.php $W/n2/writable/node.db full | grep -q users.create"
req -d x=1 $(U 2)/edituser/$UID2 >/dev/null
check "modificare email si stergere grup/permisiune replicate" "same 1 2 3 && php $E/dump.php $W/n2/writable/node.db full | grep -q changed@example.com && ! php $E/dump.php $W/n2/writable/node.db full | grep -q users.create"
UID3=$(req -d name=sterg $(U 1)/adduser | cut -d' ' -f2); req -d x=1 $(U 1)/deluser/$UID3 >/dev/null
check "stergere definitiva de cont replicata" "same 1 2 3 && ! php $E/dump.php $W/n3/writable/node.db full | grep -q sterg"
login 2 A admin@example.com
check "login printr-o replica" "[ \"\$(me 3 A)\" = 'n1 admin' ] && sleep 0.2 && same 1 2 3"
TOKEN=$(req -d x=1 $(U 1)/token/$UID2)
NOPERM=$TOKEN
check "token fara permisiune respins de API cluster" "[ \$(code -H 'Authorization: Bearer $NOPERM' $(U 1)/cluster/api/status) = 403 ]"
check "token API functioneaza prin orice nod" "[ \"\$(req -H 'Authorization: Bearer $TOKEN' $(U 3)/api)\" = 'n1 ion' ]"
req -d v=cluster.php $(U 2)/opt >/dev/null
check "Settings replicat in tot clusterul" "same 1 2 3 && php $E/dump.php $W/n3/writable/node.db full | grep -q cluster.php"

down 3
check "cu 2 din 3 scrierile merg" "[ \"\$(req -d name=prune $(U 1)/add)\" = n1 ]"
up 3; ticks 3
check "nodul revenit recupereaza prin coada" "same 1 2 3"

down 1; ticks 14
check "failover automat: un singur primar" "[ \$(primaries) = 1 ]"
[ $(role 2) = primary ] && { P=2; S=3; } || { P=3; S=2; }
rm -f "$W/jarB"; login $S B changed@example.com
check "dupa failover conturile exista: login reusit" "[ \"\$(me $S B)\" = 'n$P ion' ]"
login $S C admin@example.com
check "administratorul se poate loga pe noul primar" "[ \"\$(me $P C)\" = 'n$P admin' ]"
check "remember-me replicat: ramane logat fara sesiune" "sed -i '/ci_session/d' $W/jarA; [ \"\$(me $S A)\" = 'n$P admin' ]"
check "token API dupa failover" "[ \"\$(req -H 'Authorization: Bearer $TOKEN' $(U $S)/api)\" = 'n$P ion' ]"
check "scriere dupa failover" "[ \"\$(req -d name=dupa $(U $S)/add)\" = n$P ]"
up 1; ticks 4
check "primarul vechi devine replica si recupereaza" "[ $(role 1) = replica ] && same 1 2 3"

down $S; down 1
sleep 5
check "primar singur raspunde 503 si nu salveaza" "[ \$(code -d name=izolat $(U $P)/add) = 503 ] && ! req $(U $P)/list | grep -q izolat"
up $S; up 1; ticks 3

sql() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->exec("UPDATE cluster_mode SET applying=1"); $d->exec($argv[2]); $d->exec("UPDATE cluster_mode SET applying=0");' "$W/n$1/writable/node.db" "$2"; }
sql $S "UPDATE products SET name='stricat' WHERE id=1; DELETE FROM cluster_log WHERE seq=3"
control $S resync >/dev/null; ticks 4
check "resincronizare rulata ca job" "same 1 2 3"

# job unic care esueaza: se repeta pana reuseste
for i in 1 2 3; do [ $i != $S ] && down $i; done
control $S resync >/dev/null; ticks 1
check "job esuat este reprogramat" "[ \$(php -r '\$d=new SQLite3(\$argv[1]); echo \$d->querySingle(\"select count(*) from queue_jobs where payload like \\\"%cluster-resync%\\\"\");' $W/n$S/writable/node.db) -ge 1 ]"
for i in 1 2 3; do [ $i != $S ] && up $i; done

pids=(); for k in $(seq 1 30); do code -d name=p$k $(U $((k%3+1)))/add > "$W/par$k" & pids+=($!); done; wait "${pids[@]}"
echo "scrieri paralele, coduri:" $(cat "$W"/par* | grep -o ... | sort | uniq -c); rm -f "$W"/par*
ticks 70
check "dupa toate: un primar si baze identice" "[ \$(primaries) = 1 ] && same 1 2 3"
check "niciun job esuat definitiv" "[ \$(for i in 1 2 3; do php -r '\$d=new SQLite3(\$argv[1]); echo \$d->querySingle(\"select count(*) from queue_jobs_failed\"),\"\\n\";' $W/n\$i/writable/node.db; done | grep -vc '^0') = 0 ]"
for i in 1 2 3; do echo "cluster.controlByKey = false" >> $W/n$i/.env; done
check "fara cheie: pagina de control cere login Shield" "[ \$(code $(U 1)/cluster/control) = 403 ] && [ \$(code -d key=$KEY -d action=status $(U 1)/cluster/control) = 403 ]"
for i in 1 2 3; do sed -i '/^cluster.controlByKey/d' $W/n$i/.env; done
echo "trecute: $OK, picate: $BAD"
