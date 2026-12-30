#!/bin/bash
# Sincronizarea fișierelor: primarul e sursa, replicile îl urmează. Fișiere noi, schimbate,
# șterse, mari, excluse, ștergeri reținute, schimbarea primarului.
# Utilizare: files.sh <dir>   (vezi cluster.sh pentru pregătire)
source "$(dirname "$0")/lib.sh"
clean() { sed -i '/^cluster\.\(files\|filePaths\|fileExclude\|fileChunk\|fileNewerThan\|jobBudget\)/d' $W/n*/.env; for i in 1 2 3; do rm -rf $W/n$i/writable/uploads/t $W/n$i/public/t $W/n$i/app/Views/t.php $W/n$i/writable/cluster/trash $W/n$i/writable/cluster/files; done; }
trap 'for p in "${PID[@]}"; do kill -- -$p 2>/dev/null; done; clean' EXIT
ENV() { for i in 1 2 3; do echo "cluster.$1" >> $W/n$i/.env; done; }
on() { for i in 1 2 3; do [ -e "$W/n$i/$1" ] || return 1; done; }
sum() { md5sum < "$W/n$1/$2" 2>/dev/null; }
files() { control $1 status | grep -o 'files: .*'; }
# o cerere semnată ca n2 către n1, ca între noduri
ask() { local body sig; body=$(php -r 'echo json_encode(json_decode($argv[1],true)+["from"=>"n2","to"=>"n1","ts"=>time()]);' "$1")
  sig=$(php -r 'echo hash_hmac("sha256",$argv[1],hash_hmac("sha256","node:n2",$argv[2]));' "$body" "$KEY")
  req -H "X-Cluster-Signature: CLUSTER-HMAC-SHA256 n2:$sig" -H 'Content-Type: application/json' -d "$body" "$(U 1)/cluster/files"; }

echo "== oprita"
clean; reset; mkdir -p $W/n1/writable/uploads/t; echo unu > $W/n1/writable/uploads/t/a.txt; ticks 3
check "implicit oprita: nimic nu se copiaza" "[ ! -e $W/n2/writable/uploads/t/a.txt ] && files 1 | grep -q 'files: off'"

echo "== pornita"
ENV 'files = true'; ENV 'filePaths = "writable,app/Views,public"'; ENV 'fileChunk = 60000'
ENV 'fileExclude = "*.db,*.db-*,.git,writable/cache,writable/logs,writable/debugbar,writable/tasks-ran"'
mkdir -p $W/n1/public/t/sub; printf 'binar\0\1\2' > $W/n1/public/t/sub/b.bin; chmod 640 $W/n1/public/t/sub/b.bin; touch -d '2020-01-02 03:04:05' $W/n1/public/t/sub/b.bin
echo '<p>cod nou</p>' > $W/n1/app/Views/t.php
head -c 400000 /dev/urandom > $W/n1/writable/uploads/t/mare.bin; : > $W/n1/writable/uploads/t/gol.txt
ticks 5
check "fisier din writable ajunge pe toate nodurile" "on writable/uploads/t/a.txt && [ \"\$(cat $W/n3/writable/uploads/t/a.txt)\" = unu ]"
check "fisier de cod al aplicatiei ajunge pe toate" "on app/Views/t.php"
check "fisier binar: acelasi continut, aceleasi drepturi si data" "[ \"\$(sum 1 public/t/sub/b.bin)\" = \"\$(sum 2 public/t/sub/b.bin)\" ] && [ \$(stat -c '%a %Y' $W/n2/public/t/sub/b.bin | tr ' ' -) = \$(stat -c '%a %Y' $W/n1/public/t/sub/b.bin | tr ' ' -) ]"
check "fisier mare, luat in bucati, si fisier gol" "[ \"\$(sum 1 writable/uploads/t/mare.bin)\" = \"\$(sum 3 writable/uploads/t/mare.bin)\" ] && [ -f $W/n2/writable/uploads/t/gol.txt ] && [ ! -s $W/n2/writable/uploads/t/gol.txt ]"
check "starea: primarul e sursa, replicile sunt la zi" "files 1 | grep -q source && files 2 | grep -q 'files: ok'"
check "setarile nodului si folderul clusterului raman ale lui" "grep -q 'nodeName = n2' $W/n2/.env && [ ! -e $W/n2/writable/cluster/files/manifest.json ] && [ \"\$(sum 1 writable/node.db)\" != '' ]"
echo local > $W/n1/writable/logs/t.log; echo doi > $W/n1/writable/uploads/t/a.txt; echo strain > $W/n2/writable/uploads/t/strain.txt; rm $W/n1/app/Views/t.php
ticks 4
check "fisier schimbat: actualizat" "[ \"\$(cat $W/n2/writable/uploads/t/a.txt)\" = doi ]"
check "fisier sters pe primar: scos de pe replici, pastrat in cos" "[ ! -e $W/n2/app/Views/t.php ] && ls $W/n2/writable/cluster/trash/*/app/Views/t.php >/dev/null"
check "versiunea inlocuita e si ea in cos" "grep -rq unu $W/n2/writable/cluster/trash/*/writable/uploads/t/"
check "fisier aparut doar pe o replica: scos" "[ ! -e $W/n2/writable/uploads/t/strain.txt ]"
check "tipare excluse (jurnale) raman locale" "[ ! -e $W/n2/writable/logs/t.log ]"

echo "== protectii"
check "cerere nesemnata: refuzata" "[ \$(code -d '{\"op\":\"head\"}' $(U 1)/cluster/files) = 401 ]"
check "nu se poate cere un fisier din afara listei (.env, cai cu ..)" "[ \$(ask '{\"op\":\"read\",\"files\":[[\".env\",0],[\"../n2/.env\",0],[\"writable/cluster/files/index.json\",0]]}' | grep -o '\"gone\":true' | wc -l) = 3 ]"
check "un fisier din lista se poate cere" "ask '{\"op\":\"read\",\"files\":[[\"writable/uploads/t/a.txt\",0]]}' | grep -q '\"data\":\"'"

echo "== stergeri multe"
mkdir -p $W/n1/public/t/multe; for i in $(seq 60); do echo $i > $W/n1/public/t/multe/f$i.txt; done; ticks 4
check "60 de fisiere noi ajung pe replici" "[ \$(ls $W/n3/public/t/multe | wc -l) = 60 ]"
rm -rf $W/n1/public/t/multe $W/n1/writable/uploads/t/mare.bin; ticks 4
check "stergerea in masa e retinuta si semnalata" "[ \$(ls $W/n2/public/t/multe | wc -l) = 60 ] && files 2 | grep -q 'removals held back'"
control 2 filesForce >/dev/null; ticks 3
check "dupa confirmare pe nod: aplicata acolo, nu si pe celalalt" "[ ! -e $W/n2/public/t/multe ] && [ \$(ls $W/n3/public/t/multe | wc -l) = 60 ] && files 2 | grep -q 'files: ok'"
control 3 filesForce >/dev/null; ticks 3

echo "== doar fisierele recente"
for i in 1 2 3; do mkdir -p $W/n$i/public/t/v; done
echo vechi > $W/n1/public/t/v/doar-primar.txt; echo identic > $W/n1/public/t/v/urcat.txt
echo identic > $W/n2/public/t/v/urcat.txt; echo al-meu > $W/n2/public/t/v/al-meu-vechi.txt
touch -d '2 years ago' $W/n1/public/t/v/doar-primar.txt $W/n1/public/t/v/urcat.txt $W/n2/public/t/v/al-meu-vechi.txt
ENV 'fileNewerThan = "3m"'; echo nou > $W/n1/public/t/v/nou.txt; echo strain > $W/n2/public/t/v/strain.txt; ticks 5
check "fisierul recent ajunge" "[ \"\$(cat $W/n2/public/t/v/nou.txt)\" = nou ]"
check "fisierul vechi nu se copiaza" "[ ! -e $W/n2/public/t/v/doar-primar.txt ]"
check "vechi pe primar, cu data noua pe replica: ramane" "[ \"\$(cat $W/n2/public/t/v/urcat.txt)\" = identic ]"
check "vechi doar pe replica: ramane" "[ -e $W/n2/public/t/v/al-meu-vechi.txt ]"
check "nou doar pe replica: scos; starea e ok" "[ ! -e $W/n2/public/t/v/strain.txt ] && files 2 | grep -q 'files: ok'"
rm $W/n1/public/t/v/nou.txt $W/n1/public/t/v/doar-primar.txt; ticks 4
check "stergerea unui fisier recent ajunge pe replica" "[ ! -e $W/n2/public/t/v/nou.txt ] && [ -e $W/n2/public/t/v/urcat.txt ]"
check "cerere de la un nod care nu stie de varsta: nu primeste lista" "ask '{\"op\":\"head\"}' | grep -q old-package"
check "exists nu spune nimic despre ce nu se sincronizeaza" "ask '{\"op\":\"exists\",\"paths\":[\".env\",\"../n2/.env\"]}' | grep -q '\"paths\":\\[\\]'"
sed -i '/^cluster\.fileNewerThan/d' $W/n*/.env; ticks 5
check "fara filtru: se copiaza si cele vechi" "[ -e $W/n2/public/t/v/urcat.txt ] && [ ! -e $W/n2/public/t/v/al-meu-vechi.txt ]"

echo "== lucru in portii"
sed -i '/^cluster\.fileChunk/d' $W/n*/.env; ENV 'jobBudget = 1'; ENV 'fileChunk = 1500'
head -c 6000000 /dev/urandom > $W/n1/writable/uploads/t/portii.bin; tick; tick
check "un fisier de 6 MB nu incape intr-o rulare" "[ ! -e $W/n2/writable/uploads/t/portii.bin ] && files 2 | grep -q 'syncing'"
for _ in $(seq 90); do tick; [ -e $W/n2/writable/uploads/t/portii.bin ] && [ -e $W/n3/writable/uploads/t/portii.bin ] && break; done
check "continua de unde a ramas pana e intreg" "[ \"\$(sum 1 writable/uploads/t/portii.bin)\" = \"\$(sum 2 writable/uploads/t/portii.bin)\" ]"
sed -i '/^cluster\.jobBudget/d;/^cluster\.fileChunk = 4000/d' $W/n*/.env

echo "== schimbarea primarului"
down 1; ticks 14; [ "$(role 2)" = primary ] && P=2 || P=3; [ $P = 2 ] && R=3 || R=2
echo nou > $W/n$P/writable/uploads/t/dupa.txt; echo ramas > $W/n1/writable/uploads/t/doar-pe-vechiul-primar.txt
up 1; ticks 8
check "noul primar devine sursa pentru toate, si pentru cel vechi" "[ \"\$(cat $W/n$R/writable/uploads/t/dupa.txt 2>/dev/null)\" = nou ] && [ \"\$(cat $W/n1/writable/uploads/t/dupa.txt 2>/dev/null)\" = nou ]"
check "ce avea in plus vechiul primar ajunge in cos, nu dispare" "[ ! -e $W/n1/writable/uploads/t/doar-pe-vechiul-primar.txt ] && ls $W/n1/writable/cluster/trash/*/writable/uploads/t/doar-pe-vechiul-primar.txt >/dev/null"
check "baza de date a ramas replicata normal" "same 1 2 3"
echo "trecute: $OK, picate: $BAD"
