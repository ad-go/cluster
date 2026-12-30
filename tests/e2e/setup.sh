#!/bin/bash
# Scriptul de instalare din browser (setup/cluster-setup.php): primul nod, apoi încă două
# adăugate prin FTP, unul de pe n1 și unul de pe n2, cu monitorizare.
# Utilizare: setup.sh <dir>   <dir>/n1 = o aplicație pregătită ca pentru cluster.sh.
# Lucrează în <dir>/setup și pornește un server FTP de test pe portul 2121.
source "$(dirname "$0")/setup_prepare.sh" "$1"
up 1; up 2; up 3; sleep 0.5

echo "== primul nod"
visit 1
check "inainte de instalare: cerinte si formularul primului nod" "req $(S 1) | grep -q 'data-first=\"1\"' && ! req $(S 1) | grep -q '<li class=\"bad\"'"
check "nume de nod gresit: refuzat" "op 1 begin '{\"name\":\"n 1\",\"url\":\"$(U 1)/\"}' | grep -q '\"ok\":false'"
FIRST="{\"name\":\"n1\",\"url\":\"$(U 1)/\",\"key\":\"$KEY\",\"dbDriver\":\"SQLite3\",\"dbName\":\"node.db\""
check "fara codul din fisier nu se poate instala" "op 1 begin '$FIRST,\"code\":\"ghicit\"}' | grep -q '\"ok\":false'"
b=$(op 1 begin "$FIRST,\"code\":\"$(cat $W/n1/writable/cluster-setup-code.txt)\"}")
copy 1; f=$(op 1 finish)
check "primul nod instalat fara FTP (e pe acest server)" "echo '$b$f' | grep -q '\"total\":0' && echo '$f' | grep -q '\"ok\":true' && [ ! -f $W/n1/writable/cluster-setup-code.txt ]"
visit 1
check "apare monitorizarea si formularul de adaugare" "req -b $W/jar1 $(S 1) | grep -q 'id=\"nodes\"' && req -b $W/jar1 $(S 1) | grep -q 'data-first=\"0\"'"
o=$(op 1 overview)
check "un nod: primar, sanatos" "echo '$o' | grep -q '\"primaries\":1' && echo '$o' | grep -q '\"role\":\"primary\"' && echo '$o' | grep -q '\"healthy\":true'"
check "aplicatia scrie pe un singur nod" "[ \"\$(req -d name=inainte $(U 1)/add)\" = n1 ]"

echo "== protectii"
check "fara cheie: doar formularul de intrare" "req $(S 1) | grep -q 'id=\"login\"' && ! req $(S 1) | grep -q 'id=\"nodes\"'"
check "fara token CSRF: refuzat" "[ \$(code -b $W/jar1 -H 'Content-Type: application/json' -d '{}' '$(S 1)?op=overview') = 403 ]"
check "apel intre noduri fara semnatura: refuzat" "[ \$(code -d '{}' '$(S 1)?op=node-status') = 403 ]"

echo "== al doilea nod, de pe n1"
check "parola FTP gresita: refuzata" "op 1 begin '$(node 2 n2 gresit)' | grep -q '\"ok\":false'"
check "folder FTP care nu e al adresei: refuzat, fara urme" "op 1 begin '$(node 2 n3)' | grep -q '\"ok\":false' && [ -z \"\$(ls $W/n3/public)\" ]"
b=$(op 1 begin "$(node 2)"); copy 1; f=$(op 1 finish)
check "copiat si instalat ($(echo "$b" | num total) fisiere)" "echo '$f' | grep -q '\"ok\":true'"
check "nodul nou are aplicatia, scriptul si setarile lui" "[ -f $W/n2/public/cluster-setup.php ] && [ -f $W/n2/vendor/autoload.php ] && grep -q 'cluster.nodeName = n2' $W/n2/.env"
check "datele locale ale lui n1 nu au fost copiate" "[ -z \"\$(ls $W/n2/writable/session/ci_* $W/n2/writable/cluster/discarded-* 2>/dev/null)\" ] && [ -f $W/n2/writable/cache/index.html ]"
check "ambele noduri au lista noua" "grep -q 'n2=' $W/n1/.env && grep -q 'n1=.*n2=' $W/n2/.env"
settle 1 2 "1 2"
check "nodul nou primeste copia completa, cu datele dinainte" "same 1 2 && php $E/dump.php $W/n2/writable/node.db full | grep -q inainte"
check "monitorizarea il arata la zi" "op 1 overview | grep -o '\"name\":\"n2\"[^}]*' | grep -q '\"role\":\"replica\",\"sync\":\"ok\"'"
check "acelasi nod nu poate fi adaugat de doua ori" "op 1 begin '$(node 2)' | grep -q '\"ok\":false'"

echo "== al treilea nod, de pe n2"
visit 2
check "pe n2 scriptul cere cheia" "req -b $W/jar2 $(S 2) | grep -q 'id=\"login\"' && op 2 login '{\"key\":\"gresit\"}' | grep -q '\"ok\":false'"
op 2 login "{\"key\":\"$KEY\"}" >/dev/null; visit 2
b=$(op 2 begin "$(node 3)"); copy 2; f=$(op 2 finish)
check "copiat si instalat de pe n2" "echo '$f' | grep -q '\"ok\":true'"
check "lista de noduri a ajuns pe toate trei" "[ \$(cat $W/n1/.env $W/n2/.env $W/n3/.env | grep -c 'cluster.nodes = .*n1=.*n2=.*n3=') = 3 ]"
settle 2 3 "1 2 3"
check "trei noduri identice" "same 1 2 3"
visit 3; op 3 login "{\"key\":\"$KEY\"}" >/dev/null; visit 3
o=$(op 3 overview)
check "monitorizarea de pe n3: trei noduri, un primar, aceeasi lista" "[ \$(echo '$o' | grep -o '\"healthy\":true' | wc -l) = 3 ] && echo '$o' | grep -q '\"primaries\":1' && echo '$o' | grep -q '\"sameNodes\":true'"
check "scriere printr-o replica, replicata pe toate" "[ \"\$(req -d name=trei $(U 3)/add)\" = n1 ] && same 1 2 3"

check "pagina de verificare: toate nodurile si scrierea de proba" "op 1 check | grep -q '\"check\":\"write.dropped\",\"ok\":true' && ! op 1 check | grep -q '\"ok\":false,\"detail'"

echo "== chei gresite"
visit 1; for _ in 1 2 3 4 5 6; do c=$(code -c "$W/jarX" -b "$W/jar1" -H "X-CSRF: ${CSRF[1]}" -H 'Content-Type: application/json' -d '{"key":"x"}' "$(S 1)?op=login"); done
check "dupa 5 chei gresite: 429" "[ $c = 429 ]"
echo "trecute: $OK, picate: $BAD"
