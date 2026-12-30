#!/bin/bash
# Scriptul de instalare, folosit dintr-un browser real (Python cu Playwright): formularul
# primului nod, adăugarea celui de-al doilea prin FTP și monitorizarea care îl aduce la zi.
# Utilizare: setup_browser.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/setup_prepare.sh" "$1"
python3 -c 'import playwright' 2>/dev/null || { echo "sarit: lipseste Python cu Playwright"; exit 0; }
up 1; up 2; sleep 0.5
r=$(python3 "$HERE/setup_browser.py" "$(U 1)" "$(U 2)" "$KEY" "$W"); done=$?; echo "$r"
OK=$(echo "$r" | grep -c '^ok'); BAD=$(echo "$r" | grep -c '^FAIL')
check "parcurs pana la capat" "[ $done = 0 ]"
check "datele celor doua noduri sunt identice" "same 1 2"
echo "trecute: $OK, picate: $BAD"
