#!/bin/bash
# Nodul din spatele unui NAT, cu internetul căzut: ce pierde și cum recuperează.
# Utilizare: nat_away.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/nat_prepare.sh" "$1"
op 4 join "$(J)" >/dev/null; visit 4; cron4
check "patru noduri la zi" "until_ok 40 'same 1 2 3 4'"

echo "== internet cazut"
N4 ip link set v1 down
s=$(date +%s%N); for i in 1 2 3; do req -d name=fara-net$i $(U 2)/add >/dev/null; done; s=$(( ($(date +%s%N) - s) / 3000000 ))
check "clusterul scrie mai departe, fara intarziere ($s ms pe scriere)" "same 1 2 3 && ! same 1 4 && [ $s -lt 2000 ]"
check "nodul 4 citeste ce are, dar nu scrie" "[ \$(code $(U 4)/list) = 200 ] && [ \$(code -d name=x $(U 4)/add) != 200 ]"
sleep 9; o=$(op 1 overview)
check "monitorizarea il arata neconectat" "echo '$o' | grep -o '\"name\":\"n4\"[^}]*' | grep -q '\"ok\":false'"
r=$(op 1 primary '{"node":"n2"}')
req -d name=la-noul-primar $(U 3)/add >/dev/null
N4 ip link set v1 up
check "revine: prinde tot din urma, de la noul primar" "echo '$r' | grep -q '\"primary\":\"n2\"' && until_ok 40 'same 1 2 3 4' && until_ok 10 'st 4 | grep -q \"\\\"primary\\\":\\\"n2\\\"\"'"
N4 ip link set v1 down; sleep 9
r=$(op 1 remove '{"node":"n3"}'); down 3
N4 ip link set v1 up
check "un nod scos in lipsa lui: afla la revenire" "echo '$r' | grep -q '\"ok\":true' && until_ok 40 '! grep -q \"^cluster.nodes.*n3=\" $W/n4/.env' && req -d name=dupa-scoatere $(U 1)/add >/dev/null && until_ok 20 'tick; same 1 2 4'"

echo "== prea mult timp plecat"
printf 'cluster.logKeep = 5\n' | tee -a $W/n1/.env >> $W/n2/.env
kill $LOOP; wait $LOOP 2>/dev/null; sleep 9
for i in $(seq 12); do req -d name=mult$i $(U 1)/add >/dev/null; done; ticks 3
cron4
check "jurnalul nu mai ajunge: ia o copie completa" "until_ok 60 'same 1 2 4'"

check "fara erori in jurnale" "! grep -hE '^(CRITICAL|ERROR)' $W/n[124]/writable/logs/*.log | grep -vE 'taking a full copy|no such table: cluster_'"
echo "trecute: $OK, picate: $BAD"
