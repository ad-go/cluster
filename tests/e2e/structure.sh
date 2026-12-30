#!/bin/bash
# Utilizare: structure.sh <dir>. O coloană adăugată și folosită imediat, înainte ca nodul să fi
# observat schimbarea (structureCheck mare): valorile ei nu au voie să se piardă pe drum.
source "$(dirname "$0")/lib.sh" "$1"
raw() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->enableExceptions(true); $d->exec("PRAGMA foreign_keys=ON"); $d->exec($argv[2]);' "$W/n$1/writable/node.db" "$2"; }
settle() { for _ in $(seq 12); do tick; sleep 0.5; same 1 2 3 && return 0; done; return 1; }
clean() { sed -i '/^cluster.\(structureCheck\|capture\)/d' $W/n*/.env; }
trap 'clean; for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done' EXIT
for mode in triggers queries; do
  clean; for i in 1 2 3; do printf 'cluster.structureCheck = 600\ncluster.capture = %s\n' $mode >> $W/n$i/.env; done
  run() { req -o /dev/null --data-urlencode "sql=$1" "$(U 1)/run"; }
  echo "== $mode"; reset
  for k in 1 2 3 4; do req -o /dev/null -d name=p$k $(U 1)/add; done; settle
  # aceeasi cerere/transactie urmatoare scrie in coloana inainte de orice ciclu
  if [ $mode = triggers ]; then w() { raw 1 "$1"; }; else w() { run "$1"; }; fi
  w "ALTER TABLE products ADD COLUMN color TEXT DEFAULT 'rosu'"; w "UPDATE products SET price = 7, color = 'verde' WHERE name = 'p1'"
  req -o /dev/null -d name=p5 $(U 2)/add; settle
  check "rand scris in coloana noua, trimis de urmatoarea cerere" "same 1 2 3 && [ \"\$(q 2 \"select color from products where name='p1'\")\" = verde ]"
  w "ALTER TABLE products ADD COLUMN size INTEGER"; w "UPDATE products SET size = id * 10 WHERE id > 2"
  settle; settle
  check "coloana completata de o migrare, doar ea schimbata" "same 1 2 3 && [ \"\$(q 3 'select sum(size) from products')\" = \"\$(q 1 'select sum(size) from products')\" ] && [ \"\$(q 1 'select sum(size) from products')\" -gt 0 ]"
  w "ALTER TABLE products DROP COLUMN size"; req -o /dev/null -d name=p6 $(U 1)/add; settle
  check "coloana stearsa si un rand nou" "same 1 2 3 && [ \$(q 2 'select count(*) from products') = 6 ]"
  check "replicile la zi, primarul fara notite ramase" "[ \$(control 2 status | grep -c sync=ok)\$(control 3 status | grep -c sync=ok)\$(q 1 'select count(*) from cluster_changes') = 110 ]"
  for i in 1 2 3; do down $i; done
done
echo "trecute: $OK, picate: $BAD"
