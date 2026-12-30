#!/bin/bash
# Utilizare: database.sh <dir>. Toată baza de date se replică singură: tabele noi,
# scrieri făcute cu orice (fără modele), chei compuse, structură, tabele ale nodului.
source "$(dirname "$0")/lib.sh" "$1"
has() { q $1 "select count(*) from sqlite_master where type='table' and name='$2'"; }
# ca un alt program care scrie în bază, cu cheile străine active
raw() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->enableExceptions(true); $d->exec("PRAGMA foreign_keys=ON"); try { $d->exec($argv[2]); echo "ok"; } catch (Throwable $e) { echo $e->getMessage(); }' "$W/n$1/writable/node.db" "$2"; }
wait_same() { for _ in $(seq ${1:-12}); do tick; sleep 1; same 1 2 3 && return 0; done; return 1; }
for i in 1 2 3; do sed -i "s|public array \$localPaths|public array \$localTables = ['node_notes'];\n    public array \$localPaths|" $W/n$i/app/Config/Cluster.php; done
for i in 1 2 3; do cp $W/n$i/.env $W/n$i/.env.keep; done
restore() { for i in 1 2 3; do sed -i '/localTables/d' $W/n$i/app/Config/Cluster.php; mv $W/n$i/.env.keep $W/n$i/.env; done; }
trap 'restore; for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done' EXIT

reset
echo "== nimic de declarat"
check ".env nu numeste nicio tabela" "! grep -qi 'tables' $W/n1/.env"
check "starea arata tabelele gasite" "control 1 status | grep -q 'database: [0-9]* tables replicated'"
req -o /dev/null -d name=primul $(U 2)/add
check "scriere obisnuita, fara model special, replicata inainte de raspuns" "same 1 2 3 && req $(U 3)/list | grep -q primul"

check "verificarea: toate nodurile, scriere de proba urmarita pana la replici" "control 2 check | grep -q 'ok   \*: test table removed from the replicas' && ! control 1 check | grep -q FAIL && [ \$(has 2 cluster_selftest) = 0 ] && same 1 2 3"
echo "== tabele noi, create si scrise direct in baza primarului"
raw 1 "CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, qty INTEGER NOT NULL DEFAULT 1);
       CREATE TABLE order_tags (order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE, tag VARCHAR(40) NOT NULL, PRIMARY KEY (order_id, tag));
       CREATE INDEX order_tags_tag ON order_tags (tag);
       CREATE TABLE loose_lines (txt TEXT, n INTEGER);
       INSERT INTO orders (product_id, qty) VALUES (1, 5), (1, 7);
       INSERT INTO order_tags VALUES (1, 'urgent'), (1, 'fragil'), (2, 'urgent');
       INSERT INTO loose_lines VALUES ('fara cheie', 1), ('dublu', 2), ('dublu', 2);" >/dev/null
for i in 1 2 3; do raw $i "CREATE TABLE node_notes (id INTEGER PRIMARY KEY, txt TEXT)" >/dev/null; done
wait_same 15
check "tabelele noi apar pe replici, cu randurile scrise inaintea triggerelor" "[ \$(has 2 orders) = 1 ] && [ \$(has 3 order_tags) = 1 ] && [ \$(q 3 'select count(*) from order_tags') = 3 ] && same 1 2 3"
check "indexul tabelei vine si el" "[ \$(q 2 \"select count(*) from sqlite_master where type='index' and name='order_tags_tag'\") = 1 ]"
check "tabela fara cheie primara e replicata, cu randuri identice" "[ \$(q 2 'select count(*) from loose_lines') = 3 ] && [ \$(q 3 \"select count(*) from loose_lines where txt='dublu'\") = 2 ]"
raw 1 "DELETE FROM loose_lines WHERE rowid = (SELECT MIN(rowid) FROM loose_lines WHERE txt = 'dublu'); UPDATE loose_lines SET n = 5 WHERE txt = 'fara cheie'; INSERT INTO loose_lines VALUES ('nou', NULL)" >/dev/null; wait_same
check "fara cheie: stergerea unui dublu, update si insert" "same 1 2 3 && [ \$(q 2 \"select count(*) from loose_lines where txt='dublu'\") = 1 ] && [ \$(q 3 \"select n from loose_lines where txt='fara cheie'\") = 5 ] && [ \$(q 2 'select count(*) from loose_lines') = 3 ]"
check "replicile raman la zi" "control 2 status | grep -q sync=ok && control 3 status | grep -q sync=ok"

echo "== scrieri facute cu orice, pe primar"
raw 1 "INSERT INTO orders (product_id, qty) VALUES (1, 9); UPDATE orders SET qty = 50 WHERE id = 1; DELETE FROM order_tags WHERE order_id = 1 AND tag = 'fragil';
       UPDATE order_tags SET tag = 'rapid' WHERE order_id = 2 AND tag = 'urgent';" >/dev/null
wait_same
check "insert, update, delete si schimbare de cheie compusa replicate" "same 1 2 3 && [ \$(q 3 'select qty from orders where id=1') = 50 ] && [ \"\$(q 2 'select tag from order_tags where order_id=2')\" = rapid ] && [ \$(q 2 'select count(*) from order_tags') = 2 ]"
raw 1 "BEGIN; INSERT INTO orders (product_id, qty) VALUES (1, 111); ROLLBACK" >/dev/null; ticks 2
check "o scriere anulata nu lasa nimic" "[ \$(q 1 'select count(*) from cluster_changes') = 0 ] && [ \$(q 2 'select count(*) from orders where qty=111') = 0 ]"
raw 1 "DELETE FROM products WHERE id = 1" >/dev/null
wait_same
check "stergere in cascada ajunge la fel pe replici" "same 1 2 3 && [ \$(q 2 'select count(*) from orders') = 0 ] && [ \$(q 3 'select count(*) from order_tags') = 0 ]"

echo "== replicile si tabelele nodului"
check "scriere directa pe replica refuzata" "raw 2 \"INSERT INTO products (name, price) VALUES ('pe ascuns', 1)\" | grep -q 'not the primary' && [ \$(q 2 \"select count(*) from products where name='pe ascuns'\") = 0 ]"
req -o /dev/null -d name=doi $(U 1)/add
check "pe replica trece doar o coloana volatila" "[ \"\$(raw 2 \"UPDATE products SET updated_at = '2030-01-01 00:00:00' WHERE name = 'doi'\")\" = ok ] && raw 2 \"UPDATE products SET price = 9 WHERE name = 'doi'\" | grep -q 'not the primary'"
raw 2 "INSERT INTO node_notes VALUES (1, 'doar aici')" >/dev/null; raw 1 "INSERT INTO node_notes VALUES (1, 'altceva')" >/dev/null; ticks 2
check "tabela nodului (localTables) ramane pe nodul ei" "[ \"\$(q 2 'select txt from node_notes')\" = 'doar aici' ] && [ \"\$(q 1 'select txt from node_notes')\" = altceva ] && [ \$(q 3 'select count(*) from node_notes') = 0 ]"
check "jurnalul de autentificari Shield ramane pe nod" "[ \"\$(raw 2 \"INSERT INTO auth_logins (ip_address, id_type, identifier, date, success) VALUES ('1.1.1.1', 'email', 'x', '2026-01-01', 0)\")\" = ok ]"

echo "== structura schimbata pe primar"
raw 1 "ALTER TABLE orders ADD COLUMN note TEXT; INSERT INTO products (name, price) VALUES ('trei', 3);" >/dev/null
raw 1 "INSERT INTO orders (product_id, qty, note) VALUES ((SELECT id FROM products WHERE name='trei'), 2, 'cu nota')" >/dev/null
for _ in $(seq 30); do tick; sleep 1; same 1 2 3 && control 2 status | grep -q sync=ok && control 3 status | grep -q sync=ok && break; done
check "coloana noua ajunge pe replici, fara copie completa" "same 1 2 3 && [ \"\$(q 2 'select note from orders')\" = 'cu nota' ] && control 2 status | grep -q sync=ok && ! ls $W/n2/writable/cluster/discarded-* >/dev/null 2>&1"
raw 1 "DROP TABLE orders; CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, qty INTEGER NOT NULL DEFAULT 1, note TEXT); INSERT INTO orders (product_id, qty) VALUES ((SELECT id FROM products WHERE name='trei'), 4)" >/dev/null
ticks 3; raw 1 "UPDATE orders SET qty = 6" >/dev/null; ticks 3
check "tabela refacuta: aceleasi randuri pe replici" "same 1 2 3 && [ \$(q 2 'select max(qty) from orders') = 6 ] && [ \$(q 3 'select count(*) from orders') = 1 ]"
raw 1 "DROP TABLE order_tags" >/dev/null; ticks 4
check "tabela stearsa pe primar dispare si de pe replici" "[ \$(has 2 order_tags) = 0 ] && [ \$(has 3 order_tags) = 0 ] && same 1 2 3"

echo "== date existente si failover"
sql 1 "INSERT INTO products (name, price) VALUES ('vechi1', 1), ('vechi2', 1)"
control 1 seed >/dev/null; wait_same
check "date vechi (seed) ajung pe replici" "same 1 2 3 && req $(U 3)/list | grep -q vechi2"
down 1; for _ in $(seq 25); do tick; sleep 1; [ "$(role 2)$(role 3)" != replicareplica ] && break; done
P=2; [ "$(role 3)" = primary ] && P=3; S=$((5-P))
check "dupa failover noul primar noteaza scrierile directe" "[ \"\$(raw $P \"INSERT INTO products (name, price) VALUES ('dupa', 1)\")\" = ok ] && ticks 3 && [ \$(q $S \"select count(*) from products where name='dupa'\") = 1 ]"
up 1; for _ in $(seq 20); do tick; sleep 1; same 1 2 3 && break; done
check "fostul primar e refuzat la scriere si ajunge la zi" "raw 1 \"INSERT INTO products (name, price) VALUES ('tarziu', 1)\" | grep -q 'not the primary' && same 1 2 3"
sql $P "UPDATE cluster_mode SET applying=0"; down $S
php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->exec("PRAGMA foreign_keys=ON"); $d->exec("INSERT INTO products (name, price) VALUES (\"nelogat\", 1)");' "$W/n$P/writable/node.db"
down $P; up $S; for _ in $(seq 25); do tick; sleep 1; [ "$(role 1)$(role $S)" != replicareplica ] && break; done
up $P; for _ in $(seq 30); do tick; sleep 1; same 1 2 3 && control $P status | grep -q sync=ok && break; done
check "primar cazut cu scrieri netrecute in jurnal: ia o copie completa la revenire" "same 1 2 3 && [ \$(q $P \"select count(*) from products where name='nelogat'\") = 0 ] && control $P status | grep -q 'sync=ok' && [ \$(q $P 'select count(*) from cluster_changes') = 0 ]"
Q=1; for i in 2 3; do [ "$(role $i)" = primary ] && Q=$i; done; R=$((Q % 3 + 1)); K=$((6 - Q - R))
control $Q remove -d node=n$R >/dev/null; ticks 2
check "nod scos: ceilalti il uita, el iese din cluster" "! grep '^cluster.nodes' $W/n$Q/.env | grep -q \"n$R=\" && ! grep '^cluster.nodes' $W/n$K/.env | grep -q \"n$R=\" && [ \$(q $K \"select count(*) from cluster_peers where name='n$R'\") = 0 ] && [ \"\$(q $R 'select role from cluster_state')\" = none ]"
req -o /dev/null -d name=indoi $(U $Q)/add; ticks 2
check "clusterul ramas scrie si replica mai departe" "same $Q $K && req $(U $K)/list | grep -q indoi"
P=$Q
check "niciun job esuat definitiv" "[ \$(q 1 'select count(*) from queue_jobs_failed') = 0 ] && [ \$(q $P 'select count(*) from queue_jobs_failed') = 0 ]"
echo "trecute: $OK, picate: $BAD"; [ $BAD = 0 ]
