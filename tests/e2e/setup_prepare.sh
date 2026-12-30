# Pregătirea comună pentru setup.sh și setup_browser.sh; se include cu "source", $1 = <dir>.
SRC=$(cd "$1" && pwd); HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
rm -rf "$SRC/setup"; mkdir -p "$SRC/setup/n1" "$SRC/setup/n2/public" "$SRC/setup/n3/public"
cp -rL "$SRC"/n1/{app,public,vendor,spark,composer.json,composer.lock,writable} "$SRC/setup/n1/"; find "$SRC/setup/n1/vendor" -name .git -prune -exec rm -rf {} +
rm -rf "$SRC/setup/n1/vendor/ci4-cluster/cluster/src"; cp -r "$HERE/../../src" "$SRC/setup/n1/vendor/ci4-cluster/cluster/src"
(cd "$SRC/setup/n1" && rm -rf writable/*.db writable/logs/*.log writable/cache/*cluster* writable/session/ci_* writable/cluster)
cp "$HERE/../../setup/cluster-setup.php" "$SRC/setup/n1/public/"
printf '%s\n' 'CI_ENVIRONMENT = production' 'database.default.DBDriver = SQLite3' 'database.default.busyTimeout = 5000' 'cluster.leaseSeconds = 4' 'cluster.electionTimeout = 7' \
  'cluster.heartbeatSeconds = 2' 'cluster.tickInterval = 0' 'cluster.electionJitterMs = 700' 'cluster.maxForwards = 2' > "$SRC/setup/n1/.env"

source "$HERE/lib.sh" "$SRC/setup"
python3 "$HERE/ftpd.py" 2121 "$W" ftpuser 'p@ss w0rd#1' & FTP=$!
trap 'kill $FTP 2>/dev/null; for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done' EXIT
source "$HERE/setup_lib.sh"
node() { echo "{\"name\":\"n$1\",\"url\":\"$(U $1)/\",\"dbDriver\":\"SQLite3\",\"dbName\":\"node.db\",\"ftpHost\":\"127.0.0.1\",\"ftpPort\":2121,\"ftpUser\":\"ftpuser\",\"ftpPass\":\"${3:-p@ss w0rd#1}\",\"ftpPath\":\"${2:-n$1}\",\"ftpTls\":\"never\"}"; }
copy() { local d t i; for i in $(seq 400); do u=$(op $1 upload); d=$(echo "$u" | num done); t=$(echo "$u" | num total); [ -n "$d" ] && [ "$d" -ge "$t" ] && break; echo "$u" | grep -q '"ok":false' && break; done; }
# rulează tick-urile prin script, ca pagina de monitorizare, până când nodul $2 e la zi
settle() { local n; for _ in $(seq 40); do for n in $3; do op $1 tick "{\"node\":\"n$n\"}" >/dev/null; done; op $1 overview | grep -o "\"name\":\"n$2\"[^}]*\"sync\":\"[a-z]*\"" | grep -q '"sync":"ok"' && return 0; done; return 1; }
# trei noduri instalate, cu pagina deschisă pe fiecare
three() {
  up 1; up 2; up 3; sleep 0.5; visit 1
  op 1 begin "{\"name\":\"n1\",\"url\":\"$(U 1)/\",\"key\":\"$KEY\",\"dbDriver\":\"SQLite3\",\"dbName\":\"node.db\",\"code\":\"$(cat $W/n1/writable/cluster-setup-code.txt)\"}" >/dev/null
  copy 1; op 1 finish >/dev/null; visit 1; req -d name=inceput $(U 1)/add >/dev/null
  for new in 2 3; do op 1 begin "$(node $new)" >/dev/null; copy 1; op 1 finish >/dev/null; settle 1 $new "1 2 3"; visit $new; op $new login "{\"key\":\"$KEY\"}" >/dev/null; visit $new; done
  check "trei noduri instalate" "same 1 2 3"
}
