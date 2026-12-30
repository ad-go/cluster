# Pregătirea comună pentru nat.sh și nat_away.sh; se include cu "source", $1 = <dir>.
# Nodul 4 rulează în altă rețea, din care doar ies conexiuni (cere root și, din all.sh, o rețea proprie).
source "$(dirname "${BASH_SOURCE[0]}")/setup_prepare.sh" "$1"
# rețeaua din spatele NAT-ului: 10.9.0.2 vede nodurile la 10.9.0.1, iar spre el totul este blocat
unshare -n sleep 3600 & NS=$!; sleep 0.3
trap 'kill $FTP $NS $LOOP 2>/dev/null; for p in "${PID[@]}"; do stop $p; done' EXIT
ip link add v0 type veth peer name v1 netns $NS || { echo "sarit: nu se poate face o retea separata"; exit 0; }
ip addr add 10.9.0.1/24 dev v0; ip link set v0 up
N4() { nsenter -t $NS -n "$@"; }
N4 ip link set lo up; N4 ip addr add 10.9.0.2/24 dev v1; N4 ip link set v1 up
N4 iptables -A INPUT -i lo -j ACCEPT; N4 iptables -A INPUT -m state --state ESTABLISHED,RELATED -j ACCEPT; N4 iptables -A INPUT -j DROP
U() { [ $1 = 4 ] && echo http://127.0.0.1:8104 || echo http://10.9.0.1:810$1; }
up() { local h=10.9.0.1 r=; [ $1 = 4 ] && { h=127.0.0.1; r="nsenter -t $NS -n"; }
  (cd "$W/n$1" && PHP_CLI_SERVER_WORKERS=8 exec setsid $r php -S $h:810$1 -t public >> "$W/s$1.log" 2>&1) & PID[$1]=$!; sleep 0.8; }
req() { case "$*" in *127.0.0.1:8104*) nsenter -t $NS -n curl -s -m 60 "$@";; *) curl -s -m 60 "$@";; esac; }
tick() { for i in 1 2 3; do [ -n "${PID[$i]}" ] && req "$(U $i)/cluster/tick?key=$TK" >/dev/null; done; }
# cronul nodului 4: un tick după altul, fiecare ține conexiunile câteva secunde
cron4() { ( while :; do req "$(U 4)/cluster/tick?key=$TK" >/dev/null; sleep 0.2; done ) & LOOP=$!; }
until_ok() { local t=$(( $(date +%s) + $1 )); shift; while [ $(date +%s) -lt $t ]; do eval "$@" && return 0; sleep 0.3; done; return 1; }
st() { op ${2:-1} overview | grep -o "\"name\":\"n$1\"[^}]*"; }

cp -r $W/n1 $W/n4; cp $W/n1/.env $W/n4/.env; printf 'cluster.natRun = 8\ncluster.natWait = 3\n' >> $W/n4/.env
rm -f $W/n4/writable/cluster-setup-code.txt; three
up 4; visit 4
check "nodul 4 vede clusterul, clusterul nu il vede" "[ \$(N4 curl -s -m 3 -o /dev/null -w '%{http_code}' $(U 1)/cluster/health) = 200 ] && ! curl -s -m 2 http://10.9.0.2:8104/ >/dev/null"
C4=$(cat $W/n4/writable/cluster-setup-code.txt)
J() { echo "{\"name\":\"n4\",\"url\":\"$(U 4)/\",\"peer\":\"$(U 2)/\",\"key\":\"${1:-$KEY}\",\"code\":\"${2:-$C4}\",\"dbDriver\":\"SQLite3\",\"dbName\":\"${3:-node.db}\"}"; }
php -r '(new SQLite3($argv[1]))->exec("CREATE TABLE straina (id INTEGER)");' $W/n4/writable/plina.db
