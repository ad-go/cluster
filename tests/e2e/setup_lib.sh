# Cererile paginii de administrare; se include după lib.sh.
declare -A CSRF
S() { echo "$(U $1)/cluster-setup.php"; }
visit() { CSRF[$1]=$(req -c "$W/jar$1" -b "$W/jar$1" "$(S $1)" | grep -o '"csrf":"[a-f0-9]*"' | cut -d'"' -f4); }
op() { req -c "$W/jar$1" -b "$W/jar$1" -H "X-CSRF: ${CSRF[$1]}" -H 'Content-Type: application/json' -d "${3:-{\}}" "$(S $1)?op=$2"; }
num() { grep -o "\"$1\":[0-9]*" | head -1 | cut -d: -f2; }
