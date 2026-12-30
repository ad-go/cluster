# Cluster Documentation

## What is Cluster?

Cluster is an **unofficial** package for CodeIgniter 4 that makes three ordinary LAMP
hosting accounts, reachable only by FTP, work as one system. Everything is PHP: nothing
has to be installed on the server and no SSH is needed.

### Goals

1. Run on cheap hosting: PHP, MySQL, FTP and a cron that calls a URL.
2. Use the official packages as much as possible.
3. Never lose data silently: writes are confirmed by a majority and differences are reported.

### Main features

- **Gateway in PHP**: any node takes requests, writes reach the primary.
- **File synchronisation**: code and uploaded files are kept the same on all nodes.
- **Visitor balancing**: every browser ends up on the node that answers it fastest.
- **Replication of the whole database**, with nothing to declare: every write, however it is made, reaches all nodes.
- **Automatic failover** by majority vote; manual promotion goes through a vote too.
- **Consistency checks**: a hash-chained log and data checksums.
- **Automatic full copy** for a node that fell behind, was reinstalled or came back with unconfirmed writes.
- **Long operations in portions**, resumed where they stopped.
- **Setup from the browser**: a single script installs the first node, copies the
  application to the next ones by FTP and monitors the cluster.
- Routes protected by **Shield** and settings in **`.env`**.

### Packages it builds on

| Package | Used for |
|---|---|
| [Shield](https://shield.codeigniter.com/) | replicated accounts, route authentication, API tokens |
| [Settings](https://github.com/codeigniter4/settings) | options changed at runtime, replicated |
| [Tasks](https://github.com/codeigniter4/tasks) | the periodic cycle |
| [Queue](https://github.com/codeigniter4/queue) | every operation that can fail |

!!! warning "State of the package"
    It is inspired by Raft and Galera but **implements neither completely**. It has been
    tried on three real hosting accounts, but only with little data; large databases and load are untested.
    Read the [Limitations](limitations.md) before production.

### License

MIT.
