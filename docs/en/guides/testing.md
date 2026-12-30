# Testing

The end-to-end tests live in `tests/e2e/` and start three applications on one computer.
The setup is described in `tests/e2e/README.md`.

| Script | Covers |
|---|---|
| `cluster.sh <dir>` | web install, accounts, API, failover, jobs, parallel writes |
| `partition.sh <dir>` | network partition, commands, the control page |
| `consistency.sh <dir>` | lagging replica, restored primary, checksums, full copy |
| `files.sh <dir>` | file synchronisation: new, changed, removed, large, excluded, removals held back |
| `database.sh <dir>` | the whole database: new tables, writes without models, composite keys, structure, node tables |
| `queries.sh <dir>` | the same without triggers (`capture = queries`) |
| `hardening.sh <dir>` | CSRF filter, interrupted jobs, work in portions, simultaneous promotions, hung node |
| `balance.sh <dir>` | visitor balancing; with Python and Playwright, in a real browser too |
| `setup.sh <dir>` | the setup script: first node, two nodes added by FTP, monitoring |
| `setup_stop.sh <dir>` | stopping and starting nodes, moving the primary role during writes |
| `setup_edit.sh <dir>` | changing the address and the database of a node |
| `setup_remove.sh <dir>` | a node removed and added again, a node that is down |
| `setup_remote.sh <dir>` | the first node installed by FTP on another server |
| `nat.sh <dir>` | a node behind a NAT: joining, delivery, no vote, stopping and removing |
| `nat_away.sh <dir>` | the same node with its internet down: catching up, changed primary and list, full copy |
| `nat_exclude.sh <dir>` | tables and subfolders the node behind a NAT does not follow |
| `setup_browser.sh <dir>` | the same script in a real browser (Python with Playwright) |
| `unique.sh <dir>` | unique values that move from one row to another |
| `structure.sh <dir>` | columns added and filled at once, with and without triggers |
| `mariadb.sh <dir> [image]` | a real MariaDB or MySQL in Docker: a user without the `TRIGGER` privilege, foreign keys, a copy of hundreds of thousands of rows during writes, a node behind a NAT |
| `bench.sh <dir>` | timings |
| `env.php <dir>/n1` | every setting can be given in `.env` |

`tests/balance/` checks, without CodeIgniter, the decision of a busy node (`choose.php`)
and the script of the start page (`start.test.js`, with Node). `tests/setup/env.php` checks
how the setup script writes the `.env` file.

`prepare.sh <dir>` makes the three applications from scratch, and `all.sh <dir>` runs the suites
in parallel (Linux, as root).

There are no PHPUnit tests. Only `mariadb.sh` runs on MariaDB; the others use SQLite.

## On the real hosting

1. Install with data you can lose and check **Status** on all nodes.
2. Write through every node, then **Compare the data of all nodes**.
3. Stop the primary, wait for the failover, write, start it again and watch it come back.
