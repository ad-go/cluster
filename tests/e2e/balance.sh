#!/bin/bash
# Balansarea vizitatorilor între noduri: redirecționări, nod aglomerat, nod nesănătos și,
# dacă există Python cu Playwright, drumul complet într-un browser real.
# Utilizare: balance.sh <dir>   (vezi cluster.sh pentru pregătire)
source "$(dirname "$0")/lib.sh"
clean() { sed -i '/^cluster\.\(balance\|localPaths\)/d' $W/n*/.env; }
trap 'for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done; clean' EXIT
ENV() { for i in 1 2 3; do echo "cluster.$1" >> $W/n$i/.env; done; }
nav() { req -H 'Sec-Fetch-Mode: navigate' "$@"; }
where() { nav -o /dev/null -w '%{http_code} %{redirect_url}' "$@"; }

echo "== oprita"
clean; reset
check "implicit oprita: rutele nu exista, paginile nu sunt mutate" "[ \$(code $(U 1)/cluster/balance/ping) = 404 ] && [ \"\$(where $(U 1)/list)\" = '200 ' ]"

echo "== pornita"
ENV 'balance = true'; ENV 'localPaths = "list"'
req -d name=b1 $(U 1)/add >/dev/null; ticks 2
check "ping: sanatate si incarcare" "req $(U 2)/cluster/balance/ping | grep -qE '\"ok\": ?true'"
check "prima pagina: trimisa la pagina de start" "where '$(U 2)/list?a=1' | grep -q '^302 .*/cluster/balance/start?to=%2Flist%3Fa%3D1'"
check "pagina de start cunoaste nodurile" "req $(U 2)/cluster/balance/start | grep -q '127.0.0.1:8103'"
check "service worker valabil pe tot site-ul" "req -i $(U 2)/cluster/balance/worker | grep -qi '^service-worker-allowed: /'"
check "sosit de la pagina de start: servit, cu cookie" "nav -i '$(U 2)/list?_cn=1' | grep -qi '^set-cookie: cluster_node_ok='"
check "cu cookie: servit direct" "[ \"\$(where -b cluster_node_ok=1 $(U 2)/list)\" = '200 ' ]"
check "formularele si cererile care nu sunt pagini nu sunt mutate" "[ \$(code -d name=b2 $(U 2)/add) = 200 ] && [ \$(code $(U 2)/list) = 200 ]"

echo "== nod aglomerat"
ENV 'balanceBusyMs = 0'
check "trimite pagina la alt nod" "where -b cluster_node_ok=1 $(U 2)/list | grep -qE '^302 http://127.0.0.1:810[13]/list\?_cn=1&_hop=1'"
check "o singura data pe vizita" "[ \"\$(where -b cluster_node_ok=1 '$(U 2)/list?_cn=1&_hop=1')\" = '200 ' ]"
check "vizitatorul logat ramane pe loc" "[ \"\$(where -b 'cluster_node_ok=1; ci_session=abc' $(U 2)/list)\" = '200 ' ]"
sed -i '/^cluster\.balanceBusyMs/d' $W/n*/.env

echo "== nod nesanatos"
sql 2 "UPDATE cluster_state SET sync='broken'"
check "trimite pagina la un nod sanatos" "where -b cluster_node_ok=1 $(U 2)/list | grep -qE '^302 http://127.0.0.1:810[13]/list'"
check "ping-ul lui spune ca nu e bun" "req $(U 2)/cluster/balance/ping | grep -qE '\"ok\": ?false'"
control 2 resync >/dev/null; ticks 4

echo "== browser real"
if python3 -c 'import playwright' 2>/dev/null; then
  rm -rf "$W/chrome"; : > $W/s1.log
  # nodurile lucreaza si cat porneste browserul, ca si cu cron
  (while sleep 1; do tick; done) & TICKS=$!
  a=$(python3 "$E/balance_browser.py" "$W/chrome" "$(U 1)/list")
  check "prima vizita ajunge pe un nod, cu pagina ceruta ($a)" "echo '$a' | grep -qE '^http://127.0.0.1:810[123]/list\?_cn=1 b1'"
  check "browserul a instalat service worker-ul" "grep -q 'cluster/balance/worker' $W/s1.log"
  kill $TICKS; down 1; (while sleep 1; do tick; done) & TICKS=$!
  b=$(python3 "$E/balance_browser.py" "$W/chrome" "$(U 1)/list")
  check "nodul de intrare cazut: pagina de start din browser duce la altul ($b)" "echo '$b' | grep -qE '^http://127.0.0.1:810[23]/list\?_cn=1 b1'"
  kill $TICKS
else
  echo "sarit: lipseste Python cu Playwright"
fi
echo "trecute: $OK, picate: $BAD"
