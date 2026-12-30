# Tables

| Table | Holds | Columns |
|---|---|---|
| `cluster_state` | one row: identity and position of the node | `role`, `primary_name`, `epoch`, `head`, `voted_epoch`, `voted_for`, `leader_seen`, `quorum_at`, `tick_at`, `sync`, `load_pos` |
| `cluster_log` | the log of changes | `seq`, `epoch`, `tbl`, `op`, `pk`, `pk_value`, `payload`, `created_at`, `hash` |
| `cluster_peers` | what is known about the peers | `name`, `url`, `acked_seq`, `contact_at`, `last_error`, `last_sync_at` |
| `cluster_changes` | rows changed on the primary, not yet in the log | `id`, `op`, `tbl`, `pk_value` |
| `cluster_mode` | one row: the node's role (read by the triggers) and how changes are noticed | `role`, `applying`, `capture` |
| `cluster_rows` | row fingerprints: of tables without a primary key and, without triggers, of all | `tbl`, `pk_value`, `hash` |

With triggers, every replicated table has three, `cluster_i_…`, `cluster_u_…` and `cluster_d_…`.
The cluster creates and renews them by itself; `service('cluster')->capture->remove()` drops them.

These tables are local to each node; do not change them by hand. The queue uses the
tables of the Queue package. Working files (copies in transit, saved logs) are in
`writable/cluster/`.
