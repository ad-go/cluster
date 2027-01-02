#!/bin/bash
# Rulează suitele în paralel, fiecare pe copia ei a aplicațiilor și în rețeaua ei (porturile nu
# se ating). Utilizare, ca root pe Linux: all.sh <dir> [suită…]   <dir> vine de la prepare.sh.
# JOBS=5 suite deodată; PYTHON=<python cu Playwright>. Rezultatele: <dir>/run/<suită>.log
E=$(cd "$(dirname "$0")" && pwd); D=$(cd "$1" && pwd); shift
S=("$@"); [ ${#S[@]} -gt 0 ] || S=(setup setup_stop setup_edit setup_remove setup_remote nat nat_cli nat_away nat_exclude twoway twofiles files database hardening cluster balance consistency queries partition unique structure indexes setup_browser)
bash "$E/prepare.sh" "$D" src; mkdir -p "$D/run"
one() {
  R=$D/run/$1; rm -rf "$R"; mkdir -p "$R"; cp -r "$D"/n[123] "$R/"; rm -f "$R"/n*/writable/logs/*.log
  [ -n "$PYTHON" ] && { mkdir -p "$R/bin"; printf '#!/bin/sh\nexec "%s" "$@"\n' "$PYTHON" > "$R/bin/python3"; chmod +x "$R/bin/python3"; export PATH="$R/bin:$PATH"; }
  t=$(date +%s); unshare -n bash -c 'ip link set lo up; exec bash "$0" "$1"' "$E/$1.sh" "$R" > "$R.log" 2>&1 < /dev/null
  grep -a '^FAIL' "$R.log"; echo "$1: $(grep -a '^trecute' "$R.log" || echo 'NETERMINATA') ($(( $(date +%s) - t )) s)$(grep -a '^sarit' "$R.log" | sed 's/^/ /')"
}
export -f one; export E D PYTHON
printf '%s\n' "${S[@]}" | xargs -P "${JOBS:-5}" -I{} bash -c 'one {}'
