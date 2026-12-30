#!/bin/bash
# Schimbarea adresei și a bazei de date a unui nod din pagina de administrare.
# Utilizare: setup_edit.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/setup_prepare.sh" "$1"; three

echo "== editare"
E3() { op ${2:-1} edit "{\"node\":\"n3\",\"dbDriver\":\"SQLite3\",\"url\":\"$(U 3)/\",$1}"; }
full() { php $E/dump.php "$W/n$1/writable/$2"; }
check "nimic schimbat: nimic facut" "E3 '\"dbName\":\"node.db\"' | grep -q '\"ok\":true,\"steps\":\[\]'"
check "adresa care nu duce la nod: refuzata" "op 1 edit '{\"node\":\"n3\",\"url\":\"$(U 2)/x/\",\"dbName\":\"\"}' | grep -q '\"ok\":false' && ! grep -q '/x/' $W/n*/.env"
r=$(op 1 edit "{\"node\":\"n3\",\"url\":\"http://localhost:8103/\",\"dbName\":\"\"}")
check "adresa noua: pe toate nodurile si in setarile lui" "echo '$r' | grep -q '\"ok\":true' && [ \$(cat $W/n[123]/.env | grep -c 'cluster.nodes = .*n3=http://localhost:8103/') = 3 ] && grep -q 'app.baseURL = http://localhost:8103/' $W/n3/.env && grep -q 'app.baseURL = $(U 1)/' $W/n1/.env"
check "replicarea merge pe adresa noua" "req -d name=adresa $(U 2)/add >/dev/null && ticks 1 && same 1 2 3 && [ \"\$(q 1 \"select url from cluster_peers where name='n3'\")\" = http://localhost:8103/ ]"
op 1 edit "{\"node\":\"n3\",\"url\":\"$(U 3)/\",\"dbName\":\"\"}" >/dev/null
r=$(E3 '"dbName":"nou.db"' 2); settle 1 3 "1 2 3"
check "baza goala: umpluta cu o copie completa" "echo '$r' | grep -q '\"ok\":true' && [ \$(full 3 nou.db) = \$(full 1 node.db) ] && grep -q 'database.default.database = nou.db' $W/n3/.env"
req -d name=in-noua $(U 1)/add >/dev/null; ticks 1
check "si primeste scrierile; cea veche ramane neatinsa" "[ \$(full 3 nou.db) = \$(full 1 node.db) ] && ! same 1 3"
r=$(E3 '"dbName":"node.db"'); settle 1 3 "1 2 3"
check "inapoi la baza lui veche: ia din jurnal ce lipseste" "echo '$r' | grep -q '\"ok\":true' && same 1 2 3"
cp $W/n2/writable/node.db $W/n3/writable/alt-nod.db; php -r '(new SQLite3($argv[1]))->exec("CREATE TABLE straina (id INTEGER)");' $W/n3/writable/straina.db
check "baza altui nod sau a altei aplicatii: refuzata, setarile raman" "E3 '\"dbName\":\"alt-nod.db\"' | grep -q '\"ok\":false' && E3 '\"dbName\":\"straina.db\"' | grep -q '\"ok\":false' && grep -q 'database.default.database = node.db' $W/n3/.env"
P1() { op 2 edit "{\"node\":\"n1\",\"dbDriver\":\"SQLite3\",\"url\":\"$(U 1)/\",\"dbName\":\"$1\"}"; }
check "primarul nu poate trece pe o baza goala" "P1 gol.db | grep -q '\"ok\":false' && grep -q 'database.default.database = node.db' $W/n1/.env"
check "dar poate ajunge altfel la aceeasi baza" "P1 $W/n1/writable/node.db | grep -q '\"ok\":true' && [ \"\$(req -d name=alta-cale $(U 2)/add)\" = n1 ] && P1 node.db | grep -q '\"ok\":true' && ticks 1 && same 1 2 3"
sed -i 's/^database.default.database = .*/database.default.database = \/nu\/exista.db/' $W/n3/.env
check "nod cu baza cazuta: apare cu eroarea lui si poate fi reparat" "op 1 overview | grep -o '\"name\":\"n3\"[^}]*' | grep -q '\"ok\":false' && E3 '\"dbName\":\"node.db\"' | grep -q '\"ok\":true'"
settle 1 3 "1 2 3"; check "si continua" "same 1 2 3"
r=$(E3 '"dbName":"iar.db"' 3); settle 3 3 "1 2 3"
check "baza schimbata de pe pagina nodului insusi" "echo '$r' | grep -q '\"ok\":true' && [ \$(full 3 iar.db) = \$(full 1 node.db) ]"
echo "trecute: $OK, picate: $BAD"
