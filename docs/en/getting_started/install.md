# Installation

Requirements: three hosting accounts with PHP 8.2+, the `curl` and `mbstring` extensions,
MySQL or MariaDB with InnoDB tables, HTTPS, and HTTP requests allowed between them.
Locally: PHP and Composer.

!!! warning
    The package has only been tried on real hosting with little data. Start with data you can lose.

## The layout

```
            www.example.com  (3 A records in DNS)
          /        |        \
   n1.example  n2.example  n3.example     each: the application + its own MySQL
```

## 1. DNS and certificates (from the control panels)

- `n1`, `n2`, `n3.example.com`: each to its own hosting. The nodes talk to each other on these names.
- `www.example.com`: three A records, one per hosting, and the domain added in every panel.
- An HTTPS certificate for `www` on all three. Automatic HTTP validation (Let's Encrypt)
  may fail with three addresses: use DNS validation or copy the certificate between panels.

Round-robin DNS does not check whether a node is healthy. If your DNS provider offers
health checks, point them at `cluster/health` (see [Monitoring](../guides/monitoring.md)).
If you cannot have three addresses, point `www` at one node and set `cluster.spread = true`
(that node is then a single point of failure).

## 2. Preparing on your computer

The package is not on Packagist. Add the folder you put it in to the application's `composer.json`:

```json
"repositories": [{ "type": "path", "url": "../CI4-Cluster", "options": { "symlink": false } }]
```

```sh
composer require ci4-cluster/cluster
php spark shield:setup
php spark cluster:setup n1
```

`cluster:setup` creates `Config/Cluster.php` and `Config/Tasks.php`, adds the gateway to
`Config/Filters.php`, the `cluster.manage` permission
to `Config/AuthGroups.php`, the helpers, a template to `.env`, and puts `cluster-setup.php`
in `public/`. It tells you what it
could not change by itself.

The whole database declared in `.env` is replicated, with no list of tables. See [Replicating data](../quick_start_guide/replicating_data.md).

## 3. `.env` (the same on all nodes, except the address, nodeName and the database)

```
CI_ENVIRONMENT = production
app.baseURL = 'https://n1.example.com/'      # the public address of this node

database.default.hostname = localhost
database.default.database = ...
database.default.username = ...
database.default.password = ...
database.default.DBDriver = MySQLi

cluster.nodeName   = n1
cluster.nodes      = "n1=https://n1.example.com/,n2=https://n2.example.com/,n3=https://n3.example.com/"
cluster.clusterKey = <at least 32 random characters>
cluster.localPaths = "/,products*"      # only public pages without forms
```

Each node is visited at its own address. Links and redirects stay on the node the visitor came
to, also when the primary executes the request. If you also use the common address `www`, add
it to `$allowedHostnames` in `Config/App.php`.

Keep `encryption`/`authtoken` settings identical on all nodes if you use them.
Upload the application by FTP, `vendor/` included. Document root: `public/`; `writable/`
must be writable and not reachable from the web.

## 4. Next

Go on with [Setup from the browser](../quick_start_guide/browser_setup.md), which writes
`.env` and copies the application to the other nodes, or with [Your first cluster, step by step](../quick_start_guide/first_cluster.md).

## Updating the code

1. Delete `vendor/ci4-cluster/` on every server and upload it again (overwriting by FTP
   may leave extra files behind).
2. Press **Install / update** on every node.

All nodes must run the same code: update them one right after the other. With
[file synchronisation](../guides/files.md) on, upload the code to the primary only.
