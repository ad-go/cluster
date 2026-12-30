# Joburi și Tasks

Taskul `cluster-cycle` pune în coadă, iar `queue:work cluster` execută:

| Job | Unde | La eșec |
|---|---|---|
| `cluster-sync` | primar: heartbeat și date lipsă, în paralel; replică: supraveghere, alegeri și cererea copiei de care are nevoie. Curăță și jurnalul | reluat la ciclul următor |
| `cluster-files` | primar: citește fișierele noi; replică: ia ce diferă, în porții (doar cu `files = true`) | reluat la ciclul următor |
| `cluster-verify` | primar, zilnic | a doua zi |
| `cluster-resync` | replică: copie completă, în porții | se reprogramează până reușește (`jobMaxAttempts`) |
| `cluster-seed` | primar: date existente, în porții | la fel |

Confirmarea unei scrieri se face pe loc, în cerere, și se oprește la majoritate.

## Porții și întreruperi

- Un job lucrează `jobBudget` secunde, apoi se pune singur în coadă pentru continuare.
  Workerul pornit de tick se oprește după același timp.
- Queue nu reia un job al cărui worker a murit (limită de timp, repornire). Ciclul
  găsește aceste joburi după `jobStuckAfter` secunde și le repune în coadă.

## Taskuri programate

`cluster:setup` adaugă în `Config/Tasks.php` apelul `\CI4Cluster\Cluster::schedule($schedule);`.

| Task | Când |
|---|---|
| `cluster-cycle` | `cycleCron` |
| `cluster-worker` (`queue:work cluster -stop-when-empty -max-time jobBudget`) | `cycleCron` |
| `cluster-verify` (`cluster:queue verify`) | zilnic la `verifyAt` |
