#!/bin/bash
# Pregătește de la zero cele trei aplicații de test, <dir>/n1..n3 (SQLite, porturile 8101-8103).
# Utilizare: prepare.sh <dir>   Cere PHP cu sqlite3 și curl, Composer și internet.
# <dir> trebuie să fie nou sau gol. Codul pachetului se copiază: rulați din nou "prepare.sh <dir> src"
# după fiecare schimbare din src/ sau setup/, ca aplicațiile de test să o primească.
set -e
P=$(cd "$(dirname "$0")/../.." && pwd); mkdir -p "$1"; D=$(cd "$1" && pwd)
code() { for i in 1 2 3; do V=$D/n$i/vendor/ci4-cluster/cluster; mkdir -p "$V"; rm -rf "$V/src" "$V/setup"; cp -r "$P/src" "$P/setup" "$P/composer.json" "$V/"; cp "$P/setup/cluster-setup.php" "$D/n$i/public/"; done; }
[ "$2" = src ] && { code; exit 0; }
[ -z "$(ls -A "$D")" ] || { echo "$D nu e gol"; exit 1; }
export COMPOSER_ALLOW_SUPERUSER=1
rm -rf "$D/pkg"; mkdir "$D/pkg"; cp -r "$P/src" "$P/setup" "$P/composer.json" "$D/pkg/"
composer create-project codeigniter4/appstarter "$D/n1" --no-dev --no-interaction --no-progress -q
cd "$D/n1"
composer remove --dev --no-update --no-interaction -q fakerphp/faker mikey179/vfsstream phpunit/phpunit
composer config repositories.cluster "{\"type\":\"path\",\"url\":\"$D/pkg\",\"options\":{\"symlink\":false}}"
composer require 'ci4-cluster/cluster:*@dev' --update-no-dev --no-interaction --no-progress -q

A=$P/tests/e2e/app
cp "$A/Web.php" app/Controllers/; cp "$A/ProductModel.php" app/Models/; cp "$A"/*_Products.php app/Database/Migrations/
printf '%s\n' 'CI_ENVIRONMENT = production' 'database.default.DBDriver = SQLite3' "database.default.database = node.db" 'database.default.DBPrefix =' > .env
php -r '
$f="app/Config/Database.php"; $s=file_get_contents($f);
$s=preg_replace("/(public array \\\$default = \[)(.*?)(\n    \];)/s", "$1$2\n        \"foreignKeys\" => true,\n        \"busyTimeout\" => 5000,$3", $s, 1, $n); if (!$n) exit(1);
file_put_contents($f,$s);'
printf 'n\nn\nn\nn\n' | php spark shield:setup > /dev/null
php spark cluster:setup n1 > /dev/null
sed -i "s|public array \$localPaths = \[\]|public array \$localPaths = ['list']|" app/Config/Cluster.php
cat >> app/Config/Routes.php <<'PHP'

$routes->get('list', 'Web::list');
$routes->get('me', 'Web::me');
$routes->post('add', 'Web::add');
$routes->post('adduser', 'Web::adduser');
$routes->post('edituser/(:num)', 'Web::edituser/$1');
$routes->post('deluser/(:num)', 'Web::deluser/$1');
$routes->post('token/(:num)', 'Web::token/$1');
$routes->get('api', 'Web::api', ['filter' => 'tokens']);
$routes->match(['GET', 'POST'], 'opt', 'Web::opt');
$routes->post('run', 'Web::run');
PHP
sed -i '/^cluster\./d; /^# cluster\./d' .env
printf '%s\n' "cluster.clusterKey = test-cluster-key-0123456789abcdef0123456789" \
  'cluster.nodes = "n1=http://127.0.0.1:8101/,n2=http://127.0.0.1:8102/,n3=http://127.0.0.1:8103/"' \
  'cluster.leaseSeconds = 4' 'cluster.electionTimeout = 7' 'cluster.heartbeatSeconds = 2' \
  'cluster.tickInterval = 0' 'cluster.electionJitterMs = 700' 'cluster.maxForwards = 2' >> .env
cd "$D"; cp -r n1 n2; cp -r n1 n3; rm -rf pkg
for i in 1 2 3; do printf 'cluster.nodeName = n%s\napp.baseURL = http://127.0.0.1:810%s/\n' $i $i >> n$i/.env; done
code; echo "gata: $D"
