#!/bin/bash
# Un nod în spatele unui NAT (n4=nat): celelalte nu îl pot apela, el deschide toate conexiunile.
# Intră în cluster de pe pagina lui și primește tot ce primește un nod obișnuit, dar nu votează.
# Utilizare: nat.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/nat_prepare.sh" "$1"

echo "== intrarea in cluster"
check "cod, cheie sau baza gresite: refuzat, nimic schimbat" "op 4 join '$(J $KEY gresit)' | grep -q '\"ok\":false' && op 4 join '$(J 0123456789012345678901234567890123456789)' | grep -q '\"ok\":false' && op 4 join '$(J $KEY $C4 plina.db)' | grep -q '\"ok\":false' && ! cat $W/n[1-4]/.env | grep -q 'n4=nat'"
r=$(op 4 join "$(J)")
check "primit printr-o replica; toate au lista noua" "echo '$r' | grep -q '\"ok\":true' && [ \$(cat $W/n[1-4]/.env | grep -c '^cluster.nodes.*n4=nat') = 4 ]"
visit 4; cron4
ticks 3
check "adresa nodului din NAT apare pe pagina si la stare" "op 1 overview | grep -q '\"ip\":\"10.9.0.2\"' && spark 1 cluster:status | grep -q 'nat (10.9.0.2)'"
check "primeste copia completa" "until_ok 40 'same 1 4'"
check "apare in monitorizare ca oricare altul" "until_ok 15 'st 4 | grep -q \"\\\"role\\\":\\\"replica\\\",\\\"sync\\\":\\\"ok\\\"\"' && op 2 overview | grep -q '\"sameNodes\":true'"

echo "== lucru obisnuit"
req -d name=imediat $(U 1)/add >/dev/null; t=$(date +%s%N); until_ok 10 'same 1 4'; t=$(( ($(date +%s%N) - t) / 1000000 ))
check "o scriere din cluster ajunge fara sa astepte tick-ul ($t ms)" "same 1 2 3 4 && [ $t -lt 3000 ]"
check "o scriere facuta prin nodul 4 ajunge la primar si inapoi" "[ \"\$(req -d name=din-nat $(U 4)/add)\" = n1 ] && until_ok 10 'same 1 2 3 4'"
check "citeste din datele lui" "[ \$(code $(U 4)/list) = 200 ] && until_ok 8 '[ \$(code $(U 4)/cluster/health) = 200 ]'"
r=$(op 1 check)
check "verificarea de pe primar trece si prin el" "echo '$r' | grep -q '\"node\":\"n4\",\"check\":\"database\",\"ok\":true' && echo '$r' | grep -q '\"check\":\"write.replicated\",\"ok\":true' && echo '$r' | grep -q '\"check\":\"nat.n4\",\"ok\":true'"
control 1 verify >/dev/null; for _ in 1 2 3; do tick; done
check "comparatia datelor il cuprinde" "grep -h 'n4' $W/n1/writable/logs/*.log | grep -qiv different; ! grep -h 'n4: DIFFERENT' $W/n1/writable/logs/*.log && same 1 4"

echo "== fara vot"
check "nu poate fi primar" "op 1 primary '{\"node\":\"n4\"}' | grep -q '\"ok\":false' && [ \"\$(role 1)\" = primary ]"
check "oprit si pornit de pe pagina altui nod" "op 2 stop '{\"node\":\"n4\"}' | grep -q '\"ok\":true' && until_ok 6 '[ \$(code $(U 4)/list) = 503 ]' && req -d name=cat-e-oprit $(U 2)/add >/dev/null && sleep 1 && ! same 1 4 && until_ok 8 'op 2 start \"{\\\"node\\\":\\\"n4\\\"}\" | grep -q \"\\\"ok\\\":true\"' && until_ok 12 'same 1 4'"
down 2
check "cu un nod cazut, majoritatea ramane 2 din 3" "[ \"\$(req -d name=doi-din-trei $(U 3)/add)\" = n1 ]"
down 3
check "votul lui nu tine loc: cu doua cazute scrierile se opresc" "[ \$(code -d name=singur $(U 1)/add) = 503 ]"
up 2; up 3; ticks 6; until_ok 15 'same 1 2 3 4'

echo "== protectii"
check "fara semnatura nu primeste nimeni ce e pentru el" "[ \$(code -d '{\"from\":\"n4\",\"seconds\":0}' $(U 1)/cluster/wait) = 401 ]"
r=$(op 1 remove '{"node":"n4"}')
check "scos din cluster" "echo '$r' | grep -q '\"ok\":true' && ! cat $W/n1/.env $W/n2/.env | grep -q 'n4=nat'"
check "fara erori in jurnale" "! grep -hE '^(CRITICAL|ERROR)' $W/n[124]/writable/logs/*.log | grep -vE 'taking a full copy|no such table: cluster_'"
echo "trecute: $OK, picate: $BAD"
