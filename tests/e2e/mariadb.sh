#!/bin/bash
# Pe un server MariaDB/MySQL real (container Docker): ce nu poate arăta SQLite.
# Utilizare, ca root: mariadb.sh <dir> [imagine]   <dir> de la prepare.sh; imaginea implicită mariadb:11.4
# Fiecare nod are baza și utilizatorul lui; la început fără dreptul TRIGGER. ROWS=200000 rânduri (cel mult un milion).
# Rulați și cu ROWS=20000: copia mică sosește odată cu modificările de structură din jurnal.
source "$(dirname "$0")/lib.sh" "$1"
IMAGE=${2:-mariadb:11.4}; ROWS=${ROWS:-200000}; NAME=cluster-test-$$; PORT=${PORT:-33061}; KEEP="database.default"
for i in 1 2 3; do cp $W/n$i/.env $W/n$i/.env.keep; done
cleanup() { for p in "${PID[@]}"; do stop $p; done; docker rm -f $NAME >/dev/null 2>&1; for i in 1 2 3; do mv -f $W/n$i/.env.keep $W/n$i/.env; done; }
trap cleanup EXIT
docker run -d --rm --name $NAME --tmpfs /var/lib/mysql:size=2500m -p 127.0.0.1:$PORT:3306 -e MARIADB_ROOT_PASSWORD=test -e MYSQL_ROOT_PASSWORD=test $IMAGE --wait-timeout=5 --innodb-flush-log-at-trx-commit=0 --log-bin-trust-function-creators=1 >/dev/null || exit 1
root() { php -r 'mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT); try { $d=new mysqli("127.0.0.1","root","test",$argv[1],(int)$argv[2]); $d->multi_query($argv[3]); do { if ($r=$d->store_result()) { while ($x=$r->fetch_row()) echo implode(" ",$x),"\n"; } } while ($d->more_results() && $d->next_result()); } catch (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }' "$1" $PORT "$2"; }
for _ in $(seq 60); do sleep 1; root "" "select 1" >/dev/null 2>&1 && sleep 1 && root "" "select 1" >/dev/null 2>&1 && break; done
for i in 1 2 3; do
  root "" "CREATE DATABASE n$i CHARACTER SET utf8mb4; CREATE USER 'n$i'@'%' IDENTIFIED BY 'test'; GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER, REFERENCES, LOCK TABLES ON n$i.* TO 'n$i'@'%'"
  sed -i "/^$KEEP/d" $W/n$i/.env
  printf '%s\n' "$KEEP.hostname = 127.0.0.1" "$KEEP.port = $PORT" "$KEEP.database = n$i" "$KEEP.username = n$i" "$KEEP.password = test" "$KEEP.DBDriver = MySQLi" "$KEEP.DBPrefix =" 'cluster.structureCheck = 0' >> $W/n$i/.env
  rm -rf $W/n$i/writable/cluster $W/n$i/writable/cache/*cluster* $W/n$i/writable/logs/*.log; up $i
done
LOCAL="'cluster_state','cluster_mode','cluster_log','cluster_peers','cluster_changes','cluster_rows','queue_jobs','queue_jobs_failed','migrations','auth_logins','auth_token_logins'"
sums() { root n$1 "SET SESSION group_concat_max_len=100000; SELECT GROUP_CONCAT(table_name) INTO @t FROM information_schema.tables WHERE table_schema='n$1' AND table_name NOT IN ($LOCAL)" >/dev/null
  for t in $(root "" "SELECT table_name FROM information_schema.tables WHERE table_schema='n$1' AND table_name NOT IN ($LOCAL) ORDER BY 1"); do echo "$t $(root n$1 "CHECKSUM TABLE $t EXTENDED" | cut -d' ' -f2)"; done; }
same() { local a; a=$(sums $1); shift; for i in "$@"; do [ "$(sums $i)" = "$a" ] || return 1; done; }
wait_same() { for _ in $(seq ${1:-10}); do tick; same 1 2 3 && return 0; sleep 1; done; return 1; }
q() { root n$1 "$2"; }
mode() { control $1 status | grep -o 'replicated ([a-z]*)'; }

echo "== $IMAGE, utilizator fara dreptul TRIGGER"
for i in 1 2 3; do control $i install | grep -E 'rror|Exception'; done; ticks 2
check "trece singur la observarea in PHP, pe toate nodurile" "[ \"\$(mode 1)\$(mode 2)\$(mode 3)\" = 'replicated (queries)replicated (queries)replicated (queries)' ] && [ \$(root '' 'select count(*) from information_schema.triggers where trigger_schema like \"n_\"') = 0 ]"
check "un primar, doua replici" "[ $(role 1)$(role 2)$(role 3) = primaryreplicareplica ]"
req -o /dev/null -d name=unu $(U 2)/add; req -o /dev/null -d name=doi $(U 1)/add
check "scrierile aplicatiei ajung pe replici" "same 1 2 3 && [ \$(q 3 'select count(*) from products') = 2 ]"
req -o /dev/null --data-urlencode "sql=UPDATE products SET price = price + 5" $(U 1)/run
check "si cele cu orice conditie" "same 1 2 3 && [ \$(q 2 'select sum(price) from products') = 12 ]"
for i in 1 2 3; do root "" "GRANT TRIGGER ON n$i.* TO 'n$i'@'%'"; done
for i in 1 2 3; do control $i install | grep -E 'rror|Exception'; done; ticks 1
check "cu dreptul TRIGGER primit, revine la triggere" "[ \"\$(mode 1)\$(mode 2)\$(mode 3)\" = 'replicated (triggers)replicated (triggers)replicated (triggers)' ]"
req -o /dev/null -d name=trei $(U 3)/add
check "scrierile merg mai departe" "same 1 2 3 && [ \$(q 2 'select count(*) from products') = 3 ]"

q 1 "ALTER TABLE products ADD COLUMN color VARCHAR(20) NOT NULL DEFAULT 'rosu', ADD COLUMN size INT NULL, ADD COLUMN stock DECIMAL(10,2) NOT NULL DEFAULT 0; UPDATE products SET color='verde' WHERE name='unu'; UPDATE products SET size=5 WHERE name='doi'; UPDATE products SET stock=1.5 WHERE name='trei'"; wait_same
filled=$(q 3 "select group_concat(concat(color, ifnull(size,'-'), stock) order by id) from products")
check "coloane adaugate si completate de o migrare ($filled)" "same 1 2 3 && [ '$filled' = 'verde-0.00,rosu50.00,rosu-1.50' ]"
echo "== valori unice mutate intre randuri, cu randuri copil"
q 1 "CREATE TABLE slots (id INT PRIMARY KEY, code VARCHAR(20) UNIQUE); CREATE TABLE slot_items (id INT PRIMARY KEY, slot_id INT NOT NULL, FOREIGN KEY (slot_id) REFERENCES slots(id) ON DELETE CASCADE)"
q 1 "INSERT INTO slots VALUES (1,'a'),(2,'b'); INSERT INTO slot_items VALUES (1,1),(2,2),(3,2)"; wait_same
q 1 "START TRANSACTION; UPDATE slots SET code='t' WHERE id=1; UPDATE slots SET code='a' WHERE id=2; UPDATE slots SET code='b' WHERE id=1; COMMIT"; wait_same
check "schimb de valori: la fel peste tot, copiii pastrati" "same 1 2 3 && [ \$(q 2 'select count(*) from slot_items') = 3 ] && [ \"\$(q 3 'select code from slots where id=1')\" = b ]"
echo "== indexuri schimbate singure"
idx() { q $1 "select ifnull(group_concat(distinct concat(table_name, '.', index_name) order by table_name, index_name), '') from information_schema.statistics where table_schema='n$1' and table_name in ('products','slot_items') and index_name <> 'PRIMARY'"; }
wait_idx() { for _ in $(seq 20); do tick; [ "$(idx 2)/$(idx 3)" = "$(idx 1)/$(idx 1)" ] && return 0; sleep 1; done; return 1; }
full() { q 1 "select count(*) from cluster_log where op='define'"; }
defines=$(full)
q 1 "ALTER TABLE products ADD KEY ix_price (price), ADD KEY ix_name_size (name(10), size)"
check "indexuri noi pe replici, fara retrimiterea tabelei" "wait_idx && [[ \$(idx 3) == *ix_price* ]] && [ $(full) = $defines ]"
q 1 "ALTER TABLE slot_items ADD KEY ix_slot (slot_id, id)"   # inlocuieste indexul facut de cheia straina
check "index care preia rolul celui al cheii straine ($(idx 1))" "wait_idx && same 1 2 3"
q 1 "ALTER TABLE products DROP KEY ix_price, DROP KEY ix_name_size"
check "indexuri sterse pe replici" "wait_idx && [[ \$(idx 2) != *ix_price* ]]"
q 1 "UPDATE products SET price = price + 1"; check "scrierile merg dupa schimbarile de index" "wait_same"

# serverul bazei închide conexiunile inactive după 5 s; un nod care tace este așteptat 10 s
kill -STOP -- -${PID[2]}; t=$(q 1 "select contact_at from cluster_peers where name='n3'"); sleep 2
curl -s -m 60 "$(U 1)/cluster/tick?key=$TK" >/dev/null; curl -s -m 60 "$(U 1)/cluster/tick?key=$TK" >/dev/null; kill -CONT -- -${PID[2]}
check "un nod care tace: raspunsul celorlalte este notat" "[ \$(q 1 \"select contact_at from cluster_peers where name='n3'\") -gt $t ] && ! grep -h 'gone away' $W/n1/writable/logs/*.log"
wait_same

echo "== alta baza de date, din pagina de administrare"
source "$(dirname "$0")/setup_lib.sh"
for i in 1 2 3; do cp "$(dirname "$0")/../../setup/cluster-setup.php" $W/n$i/public/; done
visit 1; op 1 login "{\"key\":\"$KEY\"}" >/dev/null; visit 1
root "" "CREATE DATABASE n3b CHARACTER SET utf8mb4; GRANT ALL ON n3b.* TO 'n3'@'%'; CREATE DATABASE alta; CREATE TABLE alta.t (id INT); GRANT ALL ON alta.* TO 'n3'@'%'; CREATE USER 'nou'@'%' IDENTIFIED BY 'p#a\"s=s 1'; GRANT ALL ON n1.* TO 'nou'@'%'"
ch() { op 1 edit "{\"node\":\"n$1\",\"url\":\"$(U $1)/\",\"dbDriver\":\"MySQLi\",\"dbHost\":\"127.0.0.1\",\"dbPort\":$PORT,\"dbName\":\"$2\",\"dbUser\":\"$3\",\"dbPass\":\"$4\"}"; }
has() { grep -q "^database.default.database = $2\$" $W/n$1/.env; }
check "parola nu apare in pagina" "op 1 overview | grep -q '\"username\":\"n3\"' && ! op 1 overview | grep -q password"
check "parola gresita sau baza altei aplicatii: refuzate" "ch 3 n3b n3 gresit | grep -q '\"ok\":false' && ch 3 alta n3 | grep -q '\"ok\":false' && has 3 n3"
r=$(ch 3 n3b n3); moved() { [ "$(root "" "CHECKSUM TABLE $2.products, $2.slots, $2.slot_items EXTENDED" | cut -d' ' -f2)" = "$(root "" "CHECKSUM TABLE n1.products, n1.slots, n1.slot_items EXTENDED" | cut -d' ' -f2)" ]; }
for _ in $(seq 10); do tick; moved 3 n3b && break; done; req -o /dev/null -d name=mutat $(U 3)/add
check "baza goala, parola pastrata: copie completa, apoi scrierile" "echo '$r' | grep -q '\"ok\":true' && has 3 n3b && moved 3 n3b && [ \$(root '' 'select count(*) from n3b.products') = 4 ]"
r=$(ch 3 n3 n3); wait_same
check "inapoi la baza lui veche: ajunge la zi" "echo '$r' | grep -q '\"ok\":true' && has 3 n3 && same 1 2 3"
check "primarul: baza goala refuzata, alt utilizator la aceeasi baza acceptat" "ch 1 alta nou 'p#a\\\"s=s 1' | grep -q '\"ok\":false'; ch 1 n1 nou 'p#a\\\"s=s 1' | grep -q '\"ok\":true' && grep -q 'username = nou' $W/n1/.env && [ \"\$(req -d name=altfel $(U 2)/add)\" = n1 ] && wait_same"

echo "== $ROWS randuri, copie completa in mai multe cereri"
for i in 1 2 3; do printf 'cluster.timeout = 2\ncluster.loadRows = 50\ncluster.jobBudget = 5\n' >> $W/n$i/.env; done
down 3
q 1 "CREATE TABLE big (a INT NOT NULL, b VARCHAR(20) NOT NULL, code VARCHAR(40) NOT NULL UNIQUE, txt VARCHAR(200), kind ENUM('z','a') NOT NULL, PRIMARY KEY (a, b)); CREATE TABLE kinds (k ENUM('z','m','a') PRIMARY KEY, n INT); CREATE TABLE loose (n INT)"; ticks 2   # tabelele sunt cunoscute inainte de randuri
q 1 "INSERT INTO kinds VALUES ('a',1),('z',2),('m',3); INSERT INTO loose VALUES (1),(1),(2)"
D='(SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9)'
q 1 "SET @cluster_applying = UNIX_TIMESTAMP(); INSERT INTO big SELECT seq DIV 7, CONCAT('k', seq MOD 7), CONCAT('c', seq), REPEAT(MD5(seq), 5), IF(seq MOD 2, 'a', 'z') FROM (SELECT 1 + a.d + 10*b.d + 100*c.d + 1000*d.d + 10000*e.d + 100000*f.d AS seq FROM $D a, $D b, $D c, $D d, $D e, $D f) s WHERE seq <= $ROWS"
ticks 1
touch $W/before; copies() { find $W/n1/writable/cluster -name 'snapshot-*.jsonl' -newer $W/before; }
# nodul 3 pornește de la zero, iar în timpul copiei primarul scrie, mutând și valori unice
root "" "DROP DATABASE n3; CREATE DATABASE n3 CHARACTER SET utf8mb4"; rm -rf $W/n3/writable/cluster $W/n3/writable/cache/*cluster*; : > $W/s1.log; up 3
req -d "key=$KEY" -d action=install $(U 3)/cluster/control >/dev/null; control 3 resync >/dev/null
t=$(date +%s); : > $W/writing
( n=0; while [ -f $W/writing ]; do
    n=$((n+1)); x=$((n * 7)); y=$((ROWS / 7 - n * 7))
    q 1 "START TRANSACTION; UPDATE big SET code='tmp' WHERE a=$x AND b='k1'; UPDATE big SET code='c$((x * 7 + 1))' WHERE a=$y AND b='k1'; UPDATE big SET code='c$((y * 7 + 1))' WHERE a=$x AND b='k1'; DELETE FROM big WHERE a=$((x + 1)) AND b='k2'; INSERT INTO big VALUES ($((ROWS + n)),'nou','nou$n','x','a'); COMMIT" && echo $n > $W/written
    sleep 0.1
  done ) & WRITER=$!
for _ in $(seq 60); do
  req "$(U 3)/cluster/tick?key=$TK" >/dev/null & req "$(U 1)/cluster/tick?key=$TK" >/dev/null; wait $!
  control 3 status | grep -q 'sync=ok' && [ "$(q 3 'select count(*) from big')" -gt 1000 ] && break
  sleep 0.3
done
rm $W/writing; wait $WRITER
pieces=$(( ($(stat -c %s $(copies) | head -1) + 262143) / 262144 )); asked=$(grep -c '\]: POST /cluster/snapshot' $W/s1.log)
for _ in $(seq 10); do tick; [ "$(sums 1)" = "$(sums 3)" ] && break; sleep 1; done   # nodul 2 nu are randurile puse pe ascuns
check "copia s-a scris in mai multe cereri ($((asked - pieces)) de scriere, $pieces de descarcare, $(( $(date +%s) - t )) s, $(cat $W/written) tranzactii intre timp)" "[ $ROWS -lt 200000 -o $asked -gt $((pieces + 1)) ] && [ $(cat $W/written) -gt 10 ]"
check "aceleasi date pe toate, cu scrierile facute in timpul copiei" "[ \"\$(sums 1)\" = \"\$(sums 3)\" ] && [ \$(q 3 'select count(*) from big') = \$(q 1 'select count(*) from big') ]"
check "cheia ENUM si tabela fara cheie, copiate intregi" "[ \$(q 3 'select count(*) from kinds') = 3 ] && [ \$(q 3 'select count(*) from loose') = 3 ]"
check "o singura copie facuta, nimic neterminat" "[ \$(copies | wc -l) = 1 ] && ! ls $W/n1/writable/cluster/*.p* 2>/dev/null"
echo "== nodul 3 in spatele unui NAT"
q 1 "DROP TABLE big"; ticks 3   # copiile de mai jos sunt mici
# o copie completă cerută chiar s-a făcut: jurnalul nodului începe de la poziția ei
copied() { local b; b=$(q 3 'select min(seq) from cluster_log'); q 1 "INSERT INTO kinds2 VALUES (NULL)"; req "$(U 1)/cluster/tick?key=$TK" >/dev/null; control 3 resync >/dev/null
  for _ in $(seq 150); do [ "$(q 3 'select min(seq) from cluster_log')" -gt "$b" ] 2>/dev/null && control 3 status | grep -q 'sync=ok' && return 0; sleep 0.3; done; return 1; }
q 1 "CREATE TABLE kinds2 (id INT AUTO_INCREMENT PRIMARY KEY)"; ticks 2
for i in 1 2 3; do down $i; sed -i 's#n3=http://127.0.0.1:8103/#n3=nat#' $W/n$i/.env; printf 'cluster.natRun = 8\ncluster.natWait = 3\n' >> $W/n$i/.env; up $i; done
: > $W/s3.log; for i in 1 2 3; do control $i install >/dev/null; done
( while [ -e $W/n3/.env.keep ]; do curl -s -m 60 "$(U 3)/cluster/tick?key=$TK" >/dev/null; sleep 0.2; done ) & CRON=$!
nat_same() { for _ in $(seq 100); do [ "$(sums 1)" = "$(sums 3)" ] && return 0; sleep 0.2; done; return 1; }
check "la zi prin conexiunea deschisa de el" "nat_same"
for i in $(seq 5); do req -d name=nat$i $(U $((i % 3 + 1)))/add >/dev/null; done
check "scrierile din cluster si cele facute prin el ajung peste tot" "nat_same && [ \$(q 3 \"select count(*) from products where name like 'nat_'\") = 5 ]"
check "copie completa prin aceeasi cale" "copied && nat_same && control 3 status | grep -q 'sync=ok'"
q 1 "INSERT INTO slots VALUES (8,'h')"; nat_same; q 3 "SELECT 1" >/dev/null
echo 'cluster.natExcludeTables = "slots"' >> $W/n3/.env; sleep 10
q 1 "INSERT INTO slots VALUES (9,'i'); INSERT INTO slot_items VALUES (9,9)"
for _ in $(seq 60); do req "$(U 1)/cluster/tick?key=$TK" >/dev/null; [ "$(q 3 'select count(*) from slot_items where id=9')" = 1 ] && break; sleep 0.3; done
check "tabela parinte exclusa pe nod: randurile copil ajung totusi" "[ \$(q 3 'select count(*) from slot_items where id=9') = 1 ] && [ \$(q 3 'select count(*) from slots where id=9') = 0 ]"
q 3 "INSERT INTO slots VALUES (77,'local')"; check "o copie completa nu atinge tabela exclusa" "copied && [ \$(q 3 \"select code from slots where id=77\") = local ] && [ \$(q 3 'select count(*) from slot_items') = \$(q 1 'select count(*) from slot_items') ]"
sed -i '/natExcludeTables/d' $W/n3/.env
check "inclusa din nou: copie completa, la fel ca primarul" "nat_same || nat_same"
check "nimeni nu l-a apelat la adresa lui" "! grep -E '\]: POST /cluster/(apply|status|vote|beat|digest|check)' $W/s3.log"
kill $CRON 2>/dev/null
[ $BAD = 0 ] || { grep -hE 'CRITICAL|ERROR|WARNING' $W/n*/writable/logs/*.log | sed 's/.*--> //' | sort | uniq -c | sort -rn | head -8 | cut -c1-300; for i in 1 2 3; do state $i; done; }
echo "trecute: $OK, picate: $BAD"
