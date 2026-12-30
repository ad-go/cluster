# Funcțiile comune testelor. Se include cu "source"; $1 = directorul cu n1..n3.
W=$(cd "$1" && pwd); E=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd); declare -A PID; OK=0; BAD=0
KEY=test-cluster-key-0123456789abcdef0123456789
TK=$(php -r "echo substr(hash_hmac('sha256','tick','$KEY'),0,32);")
U() { echo "http://127.0.0.1:810$1"; }
up()   { (cd "$W/n$1" && PHP_CLI_SERVER_WORKERS=6 exec setsid php -S 127.0.0.1:810$1 -t public >> "$W/s$1.log" 2>&1) & PID[$1]=$!; sleep 0.8; }
# Un server care ține o cerere deschisă (nodul din NAT) nu se oprește la TERM și ar rămâne pe port pentru testul următor
stop() { kill -- -$1 2>/dev/null; for _ in 1 2 3 4 5; do kill -0 -- -$1 2>/dev/null || return 0; sleep 0.1; done; kill -9 -- -$1 2>/dev/null; }
down() { stop "${PID[$1]}"; wait "${PID[$1]}" 2>/dev/null; unset "PID[$1]"; sleep 0.3; }
trap 'for p in "${PID[@]}"; do stop $p; done' EXIT
req() { curl -s -m 40 "$@"; }
code() { req -o /dev/null -w '%{http_code}' "$@"; }
control() { local n=$1 a=$2; shift 2; req -d key=$KEY -d action=$a "$@" "$(U $n)/cluster/control"; }
tick() { for i in "${!PID[@]}"; do req "$(U $i)/cluster/tick?key=$TK" >/dev/null; done; }
ticks() { for _ in $(seq $1); do tick; sleep 1; done; }
state() { control $1 status | grep -o 'node=.*head=[0-9]*'; }
role() { state $1 | grep -o 'role=[a-z]*' | cut -d= -f2; }
primaries() { for i in "${!PID[@]}"; do role $i; done | grep -c primary; }
fp() { php "$E/dump.php" "$W/n$1/writable/node.db"; }
same() { local a; a=$(fp $1); shift; for i in "$@"; do [ "$(fp $i)" = "$a" ] || return 1; done; }
login() { rm -f "$W/jar$2"; req -c "$W/jar$2" -b "$W/jar$2" -o /dev/null -d "email=$3" -d 'password=Test-only-Pa55-xyz!' -d remember=1 "$(U $1)/login"; }
me() { req -c "$W/jar$2" -b "$W/jar$2" "$(U $1)/me"; }
check() { if eval "$2"; then OK=$((OK+1)); echo "ok   $1"; else BAD=$((BAD+1)); echo "FAIL $1"; fi; }

reset() { for i in "${!PID[@]}"; do down $i; done; for i in 1 2 3; do rm -f "$W/n$i/writable/node.db" "$W/n$i"/writable/logs/*.log "$W/n$i"/writable/cache/*cluster* "$W/n$i"/writable/session/ci_*; rm -rf "$W/n$i/writable/cluster"; up $i; done; for i in 1 2 3; do control $i install | grep -E 'rror|Exception'; done; ticks 2; }
# sql: schimbă datele pe ascuns (ocolind triggerele), ca o stricăciune
sql() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->exec("UPDATE cluster_mode SET applying=1"); $d->exec($argv[2]); $d->exec("UPDATE cluster_mode SET applying=0");' "$W/n$1/writable/node.db" "$2"; }
q() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); echo $d->querySingle($argv[2]);' "$W/n$1/writable/node.db" "$2"; }
spark() { (cd "$W/n$1" && php spark "${@:2}" 2>&1); }
