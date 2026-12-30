#!/bin/bash
# Oprirea, pornirea și mutarea rolului de primar din pagina de administrare.
# Utilizare: setup_stop.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/setup_prepare.sh" "$1"; three

echo "== oprire si pornire"
role() { op ${2:-1} overview | grep -o "\"name\":\"n$1\"[^}]*\"role\":\"[a-z]*\"" | sed 's/.*"role":"//;s/"//'; }
r=$(op 2 stop '{"node":"n3"}')
check "replica oprita de pe pagina altui nod" "echo '$r' | grep -q '\"ok\":true' && op 1 overview | grep -o '\"name\":\"n3\"[^}]*' | grep -q '\"stopped\":true'"
check "nodul oprit: 503 vizitatorilor si monitorizarii, tick-ul nu face nimic" "[ \$(code $(U 3)/list)\$(code -d name=x $(U 3)/add)\$(code $(U 3)/cluster/health) = 503503503 ] && req '$(U 3)/cluster/tick?key=$TK' | grep -q skipped"
check "ceilalti doi scriu mai departe, el nu primeste" "[ \"\$(req -d name=cat-oprit $(U 2)/add)\" = n1 ] && ticks 1 && same 1 2 && ! same 1 3"
check "inca unul nu poate fi oprit: s-ar pierde majoritatea" "op 1 stop '{\"node\":\"n2\"}' | grep -q '\"ok\":false'"
check "verificarea il arata oprit, nu defect" "op 1 check | grep -o '{[^}]*\"reach\"[^}]*}' | grep -q '\"ok\":null,\"detail\":\"stopped\"' && op 1 check | grep -q '\"check\":\"write.replicated\",\"ok\":true'"
r=$(op 3 start '{"node":"n3"}'); settle 1 3 "1 2 3"
check "pornit de pe pagina lui: ajunge singur la zi" "echo '$r' | grep -q '\"ok\":true' && same 1 2 3 && [ \$(code $(U 3)/list) = 200 ]"
r=$(op 3 stop '{"node":"n1"}'); N=$(echo "$r" | grep -o '"primary":"n[23]"' | cut -d'"' -f4)
check "primarul oprit: intai preda rolul ($N)" "echo '$r' | grep -q '\"ok\":true' && [ -n '$N' ] && [ \"\$(role ${N#n} 2)\" = primary ] && op 2 overview | grep -q '\"primaries\":1'"
check "scrierile merg la noul primar" "[ \"\$(req -d name=dupa-predare $(U 2)/add)\" = $N ] && [ \$(code $(U 1)/list) = 503 ]"
op 1 start '{"node":"n1"}' >/dev/null; settle 2 1 "1 2 3"
check "fostul primar revine ca replica, cu tot ce a pierdut" "[ \$(role 1 2) = replica ] && same 1 2 3"
# rolul inapoi pe n1, cat timp un vizitator scrie fara pauza
( i=0; while [ ! -f $W/gata ]; do i=$((i+1)); [ "$(code -d name=flux$i $(U 2)/add)" = 200 ] && echo flux$i >> $W/scrise; done ) & WR=$!
sleep 1; r=$(op 2 primary '{"node":"n1"}'); sleep 1; touch $W/gata; wait $WR; settle 1 2 "1 2 3"; settle 1 3 "1 2 3"
lost=$(for x in $(cat $W/scrise); do php $E/dump.php $W/n1/writable/node.db full | grep -q "\"$x\"" || echo $x; done | wc -l)
check "rol mutat in timp ce se scrie: nicio scriere confirmata pierduta ($(wc -l < $W/scrise) scrise, $lost pierdute)" "echo '$r' | grep -q '\"primary\":\"n1\"' && [ $lost = 0 ] && [ \$(role 1) = primary ] && same 1 2 3 && [ -z \"\$(ls $W/n2/writable/cluster/discarded-* $W/n3/writable/cluster/discarded-* 2>/dev/null)\" ]"

echo "== doua noduri"
op 1 remove '{"node":"n3"}' >/dev/null; ticks 1
r=$(op 1 stop '{"node":"n2"}')
check "replica oprita: primarul scrie singur" "echo '$r' | grep -q '\"ok\":true' && [ \"\$(req -d name=singur $(U 1)/add)\" = n1 ]"
check "ultimul nod pornit nu poate fi oprit" "op 1 stop '{\"node\":\"n1\"}' | grep -q '\"ok\":false' && [ \$(code $(U 1)/list) = 200 ]"
op 1 start '{"node":"n2"}' >/dev/null; settle 1 2 "1 2"
check "pornita: la zi" "same 1 2"
r=$(op 1 stop '{"node":"n1"}')
check "primarul oprit de pe pagina lui: replica ii ia locul" "echo '$r' | grep -q '\"ok\":true.*\"primary\":\"n2\"' && [ \"\$(req -d name=pe-n2 $(U 2)/add)\" = n2 ]"
op 1 start '{"node":"n1"}' >/dev/null; settle 2 1 "1 2"
check "si revine" "same 1 2 && [ \$(role 1 2)\$(role 2) = replicaprimary ]"
echo "trecute: $OK, picate: $BAD"
