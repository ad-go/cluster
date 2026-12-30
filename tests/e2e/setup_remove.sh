#!/bin/bash
# Un nod scos din cluster și adăugat din nou, apoi un nod căzut, din pagina de administrare.
# Utilizare: setup_remove.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/setup_prepare.sh" "$1"; three

echo "== un nod scos si adaugat din nou"
check "primarul nu poate fi scos" "op 2 remove '{\"node\":\"n1\"}' | grep -q '\"ok\":false'"
r=$(op 2 remove '{"node":"n3"}')
check "scos de pe pagina unei replici" "echo '$r' | grep -q '\"ok\":true,\"missed\":\[\]' && ! cat $W/n1/.env $W/n2/.env | grep -q '^cluster.nodes.*n3=' && op 1 overview | grep -q '\"sameNodes\":true'"
for _ in 1 2 3; do ticks 1; done
php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->enableExceptions(true); $d->exec("INSERT INTO products (name, price) VALUES (\"singur\", 9)");' "$W/n3/writable/node.db" 2>/dev/null
check "nodul scos ramane de sine statator: accepta scrieri" "php $E/dump.php $W/n3/writable/node.db full | grep -q singur"
check "ceilalti doi merg mai departe" "[ \"\$(req -d name=fara3 $(U 2)/add)\" = n1 ] && settle 1 2 '1 2' && same 1 2 && ! same 1 3"
b=$(op 1 begin "$(node 3)"); copy 1; f=$(op 1 finish); settle 1 3 "1 2 3"
check "adaugat din nou: datele lui sunt inlocuite cu ale clusterului" "echo '$f' | grep -q '\"ok\":true' && same 1 2 3 && ! php $E/dump.php $W/n3/writable/node.db full | grep -q singur"
check "si primeste din nou scrierile" "[ \"\$(req -d name=patru $(U 3)/add)\" = n1 ] && same 1 2 3"
echo "== cadere"
down 1; ticks 14
o=$(op 2 overview)
check "monitorizarea arata nodul cazut si noul primar" "echo '$o' | grep -o '\"name\":\"n1\"[^}]*' | grep -q '\"ok\":false' && echo '$o' | grep -q '\"primaries\":1'"
up 1; ticks 6
echo "trecute: $OK, picate: $BAD"
