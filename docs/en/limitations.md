# Limitations

- Tried on three real hosting accounts (Apache, HTTPS, MariaDB 11.4 and 10.5, MySQL 5.7), with
  little data. Untested: large databases, load.
- On MySQL before 8.0.1 and MariaDB before 10.6 the queue cannot skip locked rows: two workers
  started at once may take the same job. If you run `queue:work` yourself, set `skipLocked` to
  `false` in `Config/Queue.php`.
- A collation a node does not have is replaced there by the closest one; the sort order may
  differ between nodes.
- The hosting's protection against robots may block requests between nodes or the FTP copy; ask
  for the addresses of the nodes to be allowed.
- The full copy is written temporarily on the primary, to `writable/cluster/`, unencrypted. A
  table without a primary key, or with a key other than integers, decimals, short texts and
  dates, is read in one request; on large tables it may exceed the time limit.
- Verifying the data holds back writes while it reads one table, one table after another.
- Visitor balancing has only been tried locally, with Chromium; see its own limits in the guide.
- A node is added with the browser setup script, also tried on real hosting.
  Removing a node from the same page has only been tried locally.
- Checksums assume the same database version on all nodes.
- Without file synchronisation (`files`), uploaded files and sessions stay on the node where
  they were created. With it they reach the replicas at the next cycle, not at once; the
  feature has only been tried locally. The cache and the logs always stay local.
- Without triggers (`capture = queries`): writes of other programs reach the replicas only
  at the periodic comparison, replicas do not refuse direct writes, and every write costs
  a read of the whole table.
- With triggers, `TRUNCATE` is not replicated.
- After a structure change other than added columns, all rows of that table are sent again.
- A node taken out comes back only by being added again, its data replaced. With two nodes
  left, writes do not wait for a majority.
- A table without a primary key is read whole at every write to it.
- Writes of other programs reach the replicas at the next cycle. If the primary fails
  before that, it takes a full copy when it returns and those writes are lost.
- Cascading deletes rely on foreign keys being active and identical on all nodes.
- With database sessions, the session table stays on each node.
- Few PHP workers mean 503 responses under simultaneous traffic.
- The nodes' clocks must run at the same rate; a clock jump can shorten or lengthen `leaseSeconds`.
- A [node behind a NAT](guides/nat.md) cannot write while disconnected. This was tried with a single
  such node (Windows, nginx), linked over HTTPS to three real hostings, with little data.
- There are no PHPUnit tests.
