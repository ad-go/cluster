#!/bin/bash
# Primul nod instalat prin FTP pe alt server decât cel pe care rulează scriptul.
# Utilizare: setup_remote.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/setup_prepare.sh" "$1"
cp -r "$W/n1" "$W/n5"; mkdir -p "$W/n6/public"   # un calculator de lucru și un hosting gol, pentru ultima parte

echo "== primul nod pe alt server decat scriptul"
up 5; up 6; visit 5
b=$(op 5 begin "{\"name\":\"a1\",\"url\":\"$(U 6)/\",\"key\":\"$KEY\",\"code\":\"$(cat $W/n5/writable/cluster-setup-code.txt)\",\"dbDriver\":\"SQLite3\",\"dbName\":\"node.db\",\"ftpHost\":\"127.0.0.1\",\"ftpPort\":2121,\"ftpUser\":\"ftpuser\",\"ftpPass\":\"p@ss w0rd#1\",\"ftpPath\":\"n6\",\"ftpTls\":\"never\"}")
copy 5; f=$(op 5 finish)
check "copiat prin FTP si instalat de la distanta" "echo '$f' | grep -q '\"ok\":true' && echo '$f' | grep -q '\"open\":\"$(U 6)/cluster-setup.php\"'"
check "nodul e primar si cere cheia; calculatorul de lucru ramane neinstalat" "req $(S 6) | grep -q 'id=\"login\"' && [ \$(code $(U 6)/cluster/health) = 200 ] && req $(S 5) | grep -q 'data-first=\"1\"'"
down 5; down 6
echo "trecute: $OK, picate: $BAD"
