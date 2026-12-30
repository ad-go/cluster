# Tabele

| Tabelă | Conținut | Coloane |
|---|---|---|
| `cluster_state` | un rând: identitatea și poziția nodului | `role`, `primary_name`, `epoch`, `head`, `voted_epoch`, `voted_for`, `leader_seen`, `quorum_at`, `tick_at`, `sync`, `load_pos` |
| `cluster_log` | jurnalul modificărilor | `seq`, `epoch`, `tbl`, `op`, `pk`, `pk_value`, `payload`, `created_at`, `hash` |
| `cluster_peers` | ce știm despre vecini | `name`, `url`, `acked_seq`, `contact_at`, `last_error`, `last_sync_at` |
| `cluster_changes` | rânduri schimbate pe primar, încă netrecute în jurnal | `id`, `op`, `tbl`, `pk_value` |
| `cluster_mode` | un rând: rolul nodului (citit de triggere) și felul în care sunt observate schimbările | `role`, `applying`, `capture` |
| `cluster_rows` | amprentele rândurilor: ale tabelelor fără cheie primară și, fără triggere, ale tuturor | `tbl`, `pk_value`, `hash` |

Cu triggere, fiecare tabelă replicată are trei, `cluster_i_…`, `cluster_u_…` și `cluster_d_…`.
Clusterul le creează și le reface singur; `service('cluster')->capture->remove()` le șterge.

Aceste tabele sunt locale fiecărui nod; nu le modificați manual. Coada folosește
tabelele pachetului Queue. Fișierele de lucru (copii în tranzit, jurnale salvate) sunt
în `writable/cluster/`.
