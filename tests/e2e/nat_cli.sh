#!/bin/bash
# Nodul din spatele NAT-ului pus numai din linia de comandă, ca după "composer require":
# cluster:join îl înscrie, cluster:connect (din cron) îi ține conexiunile.
# Utilizare: nat_cli.sh <dir>   (ca nat.sh)
source "$(dirname "$0")/nat_prepare.sh" "$1"

# ca după cluster:setup n4 pe un server nou: nume și cheie proprie, fără lista de noduri
sed -i '/^cluster\.\(nodeName\|nodes\|clusterKey\)/d' $W/n4/.env
printf 'cluster.nodeName = n4\ncluster.clusterKey = %064d\napp.baseURL = %s/\ndatabase.default.database = node.db\n' 0 "$(U 4)" >> $W/n4/.env
join() { (cd $W/n4 && N4 env CLUSTER_KEY="${1:-$KEY}" php spark cluster:join n4 "$(U 2)/" </dev/null 2>&1); }
# cronul nodului 4, fără server web
connect4() { ( cd $W/n4; while :; do N4 php spark cluster:connect >> $W/connect.log 2>&1; sleep 0.2; done ) & LOOP=$!; }

echo "== intrarea in cluster"
r=$(join gresit-0123456789012345678901234567890123)
check "cheie gresita: refuzat, nimic schimbat" "! cat $W/n[1-4]/.env | grep -q 'n4=nat'"
r=$(join); echo "$r" > $W/join.log
check "inscris din linia de comanda; toate au lista noua" "[ \$(cat $W/n[1-4]/.env | grep -c '^cluster.nodes.*n4=nat') = 4 ]"
check "a doua oara: refuzat" "join | grep -q 'already has cluster.nodes'"
connect4
check "primeste copia completa" "until_ok 60 'same 1 4'"

echo "== lucru obisnuit"
req -d name=imediat $(U 1)/add >/dev/null
check "o scriere din cluster ajunge la el" "until_ok 20 'same 1 2 3 4'"
check "o scriere facuta prin nodul 4 ajunge la primar si inapoi" "[ \"\$(req -d name=din-nat $(U 4)/add)\" = n1 ] && until_ok 20 'same 1 2 3 4'"
check "cluster:connect refuzat pe un nod public" "(cd $W/n2 && php spark cluster:connect 2>&1) | grep -q 'behind a NAT'"
check "fara erori in jurnale" "! grep -hE '^(CRITICAL|ERROR)' $W/n[124]/writable/logs/*.log | grep -vE 'taking a full copy|no such table: cluster_'"
[ $BAD = 0 ] || { cat $W/join.log; tail -20 $W/connect.log; grep -hE '^(CRITICAL|ERROR)' $W/n4/writable/logs/*.log | head; }
echo "trecute: $OK, picate: $BAD"
