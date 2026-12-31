#!/bin/bash
# Foldere din writable sincronizate în ambele sensuri cu un nod din spatele unui NAT (twoWayFiles).
# Utilizare: twofiles.sh <dir>   (ca setup.sh)
source "$(dirname "$0")/nat_prepare.sh" "$1"
sync2() { spark 4 cluster:twoway "$@"; }
S1=$W/n1/writable/shared; S2=$W/n2/writable/shared; S4=$W/n4/writable/shared
# conținutul folderului: nume și amprente
tree() { (cd "$1" 2>/dev/null && find . -type f -print0 | sort -z | xargs -0 -r md5sum); }
egal() { [ "$(tree $S1)" = "$(tree $S4)" ]; }
# cerere semnată ca nodul 4, ca să se vadă ce refuză primarul
ask() { local body sig
  body="{\"from\":\"n4\",\"to\":\"n1\",\"ts\":$(date +%s),$1}"
  sig=$(php -r 'echo hash_hmac("sha256", $argv[2], hash_hmac("sha256", "node:n4", $argv[1]));' "$KEY" "$body")
  req -H "X-Cluster-Signature: CLUSTER-HMAC-SHA256 n4:$sig" -H 'Content-Type: application/json' -d "$body" "$(U 1)/cluster/files"; }

for i in 1 2 3; do printf 'cluster.files = true\ncluster.filePaths = "writable/shared"\ncluster.fileChunk = 60000\n' >> $W/n$i/.env; done
printf 'cluster.twoWayFiles = "shared"\ncluster.fileChunk = 60000\ncluster.files = true\n' >> $W/n4/.env
r=$(op 4 join "$(J)"); check "intra in cluster" "echo '$r' | grep -q '\"ok\":true'"; [ $BAD = 0 ] || { echo "$r"; exit 1; }
visit 4; cron4; ticks 4; kill $LOOP; sleep 10
rm -rf $S1 $S2 $S4 $W/n3/writable/shared; mkdir -p $S1 $S4/sub
echo de-pe-nod > $S4/a.txt; head -c 300000 /dev/urandom > $S4/sub/mare.bin; : > $S4/gol; echo de-pe-primar > $S1/c.txt

echo "== prima rulare"
out=$(sync2); ticks 3
check "cu scrierea oprita: fisierele nodului pleaca, de pe primar nu vine nimic" "[ -f $S1/a.txt ] && cmp -s $S4/sub/mare.bin $S1/sub/mare.bin && [ -f $S1/gol ] && [ ! -e $S4/c.txt ] && echo '$out' | grep -q 'would=1'"
check "nimic nu se sterge la prima rulare" "[ -f $S1/c.txt ]"
printf 'cluster.twoWayWrite = true\n' >> $W/n4/.env; sync2 >/dev/null; ticks 3
check "cu scrierea pornita: vine si ce e doar pe primar" "egal && [ -f $S4/c.txt ]"
check "ajung si pe replici" "[ \"\$(tree $S2)\" = \"\$(tree $S1)\" ]"
out=$(sync2)
check "a doua rulare nu muta nimic" "echo '$out' | grep -q 'sent=0 fetched=0 removed=0 deleted=0'"

echo "== modificari"
sleep 1; echo v2-nod > $S4/a.txt; echo v2-primar > $S1/c.txt; sync2 >/dev/null; ticks 2
check "modificare in fiecare sens" "egal && grep -q v2-nod $S1/a.txt && grep -q v2-primar $S4/c.txt"
sleep 1; echo al-nodului > $S4/a.txt; echo al-primarului-mai-lung > $S1/a.txt; out=$(sync2); ticks 2
check "conflict: castiga nodul, cealalta versiune ramane in cos" "egal && grep -q al-nodului $S1/a.txt && grep -rq al-primarului $W/n1/writable/cluster/trash && echo '$out' | grep -q 'conflicts=1'"

echo "== stergeri"
rm $S4/a.txt; rm $S1/c.txt; sync2 >/dev/null; ticks 3
check "stergerile trec in ambele sensuri, cu copie in cos" "egal && [ ! -e $S1/a.txt ] && [ ! -e $S4/c.txt ] && [ ! -e $S2/a.txt ] && find $W/n4/writable/cluster/trash -name c.txt | grep -q ."
for i in $(seq 40); do echo $i > $S4/sub/f$i; done; sync2 >/dev/null; ticks 2
rm $S4/sub/f*; out=$(sync2)
check "stergere in masa: retinuta" "[ \$(ls $S1/sub | wc -l) = 41 ] && echo '$out' | grep -q 'held=40'"
sync2 --force >/dev/null; ticks 2
check "confirmata: aplicata" "egal && [ \$(ls $S1/sub | wc -l) = 1 ]"

echo "== protectii"
r=$(ask '"op":"shared-put","parts":[{"path":"app/Config/x.php","offset":0,"data":"eA==","hash":"00000000000000000000000000000000","mtime":1,"mode":420,"last":true},{"path":"writable/shared/../../.env","offset":0,"data":"eA==","hash":"00000000000000000000000000000000","mtime":1,"mode":420,"last":true}]')
check "nodul nu poate scrie in afara folderelor din writable" "[ \$(echo '$r' | grep -o refused | wc -l) = 2 ] && [ ! -e $W/n1/app/Config/x.php ]"
r=$(ask '"op":"shared-list","folders":["writable/logs"],"after":""')
check "nici alt folder decat cele sincronizate de primar" "echo '$r' | grep -q not-synchronised-here"

echo "== vechime"
for i in 1 2 3; do printf 'cluster.fileNewerThan = "1m"\n' >> $W/n$i/.env; done
echo vechi > $S4/vechi.txt; touch -d '3 months ago' $S4/vechi.txt; echo nou > $S4/nou.txt; sync2 >/dev/null; ticks 2
check "fisierul vechi nu pleaca, cel nou da" "[ ! -e $S1/vechi.txt ] && [ -f $S1/nou.txt ]"
touch -d '3 months ago' $S4/nou.txt; sync2 >/dev/null; ticks 2
check "imbatranit pe o parte: nu e sters de pe cealalta" "[ -f $S1/nou.txt ] && [ -f $S4/nou.txt ]"

echo "== fara legatura"
for i in 1 2 3; do down $i; done
echo scris-fara-legatura > $S4/offline.txt; sync2 >/dev/null
check "nodul scrie si fara cluster" "[ -f $S4/offline.txt ]"
up 1; up 2; up 3; ticks 6; sync2 >/dev/null; ticks 2
check "la revenire ajunge" "grep -q scris-fara-legatura $S1/offline.txt"
check "fara erori in jurnale" "! grep -hE '^(CRITICAL|ERROR)' $W/n[1234]/writable/logs/*.log | grep -vE 'no such table: cluster_|read-only|replica|two-way synchronisation'"
echo "trecute: $OK, picate: $BAD"
