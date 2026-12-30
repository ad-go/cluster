# Synchronising files

The database is replicated through the log. Files (the application's code and what it
writes under `writable`) are kept the same on all nodes by this feature:

```
cluster.files = true
```

!!! warning
    The feature has only been tried locally. Start with files you also have elsewhere.

## How it works

1. **The primary is the source**, as for the database.
2. Every cycle a replica asks the primary. One short answer, a digest of all the files,
   tells whether anything changed.
3. If so, the replica takes the list (paths, sizes, content hashes) and downloads the
   files that differ: several per request, large ones in pieces. A file is put in its
   place only after the received content has been verified.
4. Finally it removes the files the primary does not have.

The work is a job, `cluster-files`: it runs for `jobBudget` seconds and goes on at the
next run where it stopped.

## What is synchronised

| Setting | Default |
|---|---|
| `filePaths` | `app`, `public`, `vendor`, `writable`, `spark`, `composer.json`, `composer.lock` |
| `fileExclude` | `.git`, `writable/cache`, `writable/logs`, `writable/debugbar` |

Never, whatever the settings say: the node's `.env` and the `writable/cluster` folder.

A pattern without `/` is tried on every name of a path (`.git`, `*.tmp`); one with `/` is
a path from the application folder (`writable/logs`).

The sessions in `writable/session` are included: with file sessions, users stay logged in
after a failover. To keep them local, add `writable/session` to `fileExclude`.

These options and `fileNewerThan` can be changed at runtime, with `setting()`, on the primary; replicas
use the list they receive from it:

```php
setting('Cluster.files', false);                       // pause
setting('Cluster.fileExclude', ['.git', 'writable/cache', 'writable/logs', 'writable/debugbar', 'writable/session']);
```

## Recent files only

```
cluster.fileNewerThan = "3m"
```

| Value | Synchronised are the files changed in |
|---|---|
| empty (default) | any time |
| `1m` | the last month |
| `3m` | the last 3 months |
| `6m` | the last 6 months |
| `1y` | the last year |

What counts is the modification date of the file on the primary. Older files are left as they
are on every node: they are not copied, replaced or removed, not even when you delete them on
the primary. The limit moves once a day, at midnight (UTC). A mistyped value stops the
synchronisation with an error.

- A file uploaded by FTP usually gets the date of the upload, so it counts as new.
- All nodes need a version of the package that knows the setting; an older one gets no files
  while the filter is set (state `old-package`).
- What was copied and has since passed the age stays on the replicas.

## Updating the code

Upload the new code by FTP **to the primary only**; replicas take it at the next cycles.
For a large update, pause synchronisation first, upload everything, then turn it on
again, so that replicas do not pick up a half-uploaded state. If migrations changed,
then press **Install / update** on every node.

!!! warning
    A file put directly on a replica is removed at the next synchronisation (it goes to
    the trash). Uploads made by visitors pass through the gateway to the primary, so they
    end up where they should.

## Safety

- **Trash.** A file that is replaced or removed is first moved to
  `writable/cluster/trash/<date>/`, where it stays for `fileTrashDays` days.
- **Many removals.** If a replica would have to remove more than 30% of its files (and more
  than 20), it removes nothing and reports it. Confirm on that node, from the control page
  (**Synchronise the files, with the removals held back**) or with
  `php spark cluster:queue files --force`. This keeps a primary with an empty or unmounted
  folder from emptying the other nodes.
- **A change of primary.** The new primary becomes the source. What the former primary had
  in addition goes to its trash; it does not vanish.

## State

The control page, `cluster-setup.php` and `cluster/api/status` show for every node:

| State | Meaning |
|---|---|
| `off` | the feature is off |
| `source` | the node is the primary |
| `ok` | the files are those of the primary |
| `syncing` | there are files left to take |
| `held` | up to date, but with removals held back |
| `old-package` | the node runs a version too old for `fileNewerThan` |
| `indexing` | the primary is still reading its new files |

## Limits

- A file uploaded to the primary reaches the replicas at the next cycle, not at once. After
  a failover in that interval, a database row may point to a file that is missing; it is
  on the former primary or in its trash.
- A file is read again only when its size or modification time changes.
- During a code update, the nodes may run different versions for a few minutes.
- Empty folders are not synchronised.
