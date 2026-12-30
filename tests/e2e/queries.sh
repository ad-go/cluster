#!/bin/bash
# Utilizare: queries.sh <dir>. Fără triggere (cluster.capture = queries): schimbările
# sunt observate în PHP, pentru scrierile făcute prin CodeIgniter. Cere ruta POST run.
source "$(dirname "$0")/lib.sh" "$1"
run() { req -o /dev/null --data-urlencode "sql=$2" "$(U $1)/run"; }
other() { php -r '$d=new SQLite3($argv[1]); $d->busyTimeout(5000); $d->exec($argv[2]);' "$W/n$1/writable/node.db" "$2"; }
wait_same() { for _ in $(seq ${1:-12}); do tick; sleep 1; same 1 2 3 && return 0; done; return 1; }
for i in 1 2 3; do sed -i '/^cluster.capture/d' $W/n$i/.env; printf 'cluster.capture = queries\ncluster.captureSweep = 5\n' >> $W/n$i/.env; done
trap 'for i in 1 2 3; do sed -i "/^cluster.capture/d" $W/n$i/.env; done; for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done' EXIT

reset
check "fara triggere in baza" "[ \$(q 1 \"select count(*) from sqlite_master where type='trigger'\") = 0 ] && control 1 status | grep -q 'tables replicated (queries)'"
req -o /dev/null -d name=primul $(U 2)/add
check "scriere prin model, replicata inainte de raspuns" "same 1 2 3 && req $(U 3)/list | grep -q primul"
check "id-ul intors de insert nu e atins" "req -d name=cont1 $(U 1)/adduser | grep -q 'n1 [0-9]' && same 1 2 3"
run 1 "CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE CASCADE, qty INTEGER NOT NULL DEFAULT 1)"
run 1 "CREATE TABLE order_tags (order_id INTEGER NOT NULL REFERENCES orders(id) ON DELETE CASCADE, tag VARCHAR(40) NOT NULL, PRIMARY KEY (order_id, tag))"
run 1 "INSERT INTO orders (product_id, qty) VALUES (1, 5), (1, 7), (1, 9)"
run 1 "INSERT INTO order_tags VALUES (1, 'urgent'), (1, 'fragil'), (2, 'urgent')"
wait_same 15
check "tabele noi si randurile lor ajung pe replici" "[ \$(q 2 'select count(*) from orders') = 3 ] && [ \$(q 3 'select count(*) from order_tags') = 3 ] && same 1 2 3"
run 1 "UPDATE orders SET qty = qty * 10 WHERE qty > 5"; run 1 "DELETE FROM order_tags WHERE tag = 'fragil'"; run 1 "UPDATE order_tags SET tag = 'rapid' WHERE order_id = 2"
check "SQL direct prin CodeIgniter: update si delete cu orice conditie, cheie compusa" "same 1 2 3 && [ \$(q 3 'select sum(qty) from orders') = 165 ] && [ \"\$(q 2 'select tag from order_tags where order_id=2')\" = rapid ]"
run 1 "UPDATE orders SET qty = 1 WHERE id = 2"; run 1 "DELETE FROM orders WHERE id IN (3)"; run 1 "INSERT INTO orders (product_id, qty) VALUES (1, 4), (1, 6)"
check "scrieri dupa cheia primara: doar randurile atinse" "same 1 2 3 && [ \$(q 2 'select qty from orders where id=2') = 1 ] && [ \$(q 3 'select count(*) from orders') = 4 ] && [ \$(q 1 \"select count(*) from cluster_changes\") = 0 ]"
n=$(q 1 'select head from cluster_state'); run 1 "UPDATE products SET updated_at = '2031-01-01 00:00:00'"
check "doar coloane volatile: nimic in jurnal" "[ \$(q 1 'select head from cluster_state') = $n ]"
run 1 "DELETE FROM products WHERE id = 1"
check "stergere in cascada gasita in tabelele copil" "same 1 2 3 && [ \$(q 2 'select count(*) from orders') = 0 ] && [ \$(q 3 'select count(*) from order_tags') = 0 ]"
req -o /dev/null -d name=doi $(U 1)/add; run 1 "DELETE FROM products"
run 1 "CREATE TABLE loose_lines (txt TEXT, n INTEGER)"; run 1 "INSERT INTO loose_lines VALUES ('a', 1), ('a', 1), ('b', 2)"; wait_same; run 1 "DELETE FROM loose_lines WHERE txt = 'b'"
check "tabela fara cheie primara, cu dubluri" "same 1 2 3 && [ \$(q 2 'select count(*) from loose_lines') = 2 ]"
run 1 "ALTER TABLE orders ADD COLUMN note TEXT"; run 1 "DROP TABLE order_tags"; ticks 3
check "coloana noua si tabela stearsa urmeaza primarul" "same 1 2 3 && [ \$(q 2 \"select count(*) from pragma_table_info('orders') where name='note'\") = 1 ] && [ \$(q 3 \"select count(*) from sqlite_master where name='order_tags'\") = 0 ]"
check "golirea unei tabele replicata" "same 1 2 3 && [ \$(q 2 'select count(*) from products') = 0 ]"
other 1 "INSERT INTO products (name, price) VALUES ('alt program', 1)"; sleep 6
wait_same 15
check "scrierea altui program e gasita de comparatia periodica" "same 1 2 3 && req $(U 2)/list | grep -q 'alt program'"
sql 1 "INSERT INTO products (name, price) VALUES ('vechi', 1)"; control 1 seed >/dev/null; wait_same
check "seed trimite din nou toate randurile" "same 1 2 3"
down 1; for _ in $(seq 25); do tick; sleep 1; [ "$(role 2)$(role 3)" != replicareplica ] && break; done
P=2; [ "$(role 3)" = primary ] && P=3; S=$((5-P))
n=$(q $P 'select head from cluster_state'); req -o /dev/null -d name=dupa $(U $P)/add
check "dupa failover noul primar trimite doar ce s-a schimbat" "[ \$((\$(q $P 'select head from cluster_state') - $n)) = 1 ] && [ \$(q $S \"select count(*) from products where name='dupa'\") = 1 ]"
up 1; for _ in $(seq 20); do tick; sleep 1; same 1 2 3 && break; done
check "fostul primar ajunge la zi" "same 1 2 3"
check "niciun job esuat definitiv" "[ \$(q $P 'select count(*) from queue_jobs_failed') = 0 ]"
echo "trecute: $OK, picate: $BAD"; [ $BAD = 0 ]
