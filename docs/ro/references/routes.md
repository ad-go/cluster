# Rute

| Rută | Protecție |
|---|---|
| `POST cluster/{apply,status,vote,beat,snapshot,digest,files,check,wait}` | autentificatorul Shield `cluster`: semnătura nodului în antetul `X-Cluster-Signature` |
| `GET cluster/tick` | același autentificator: `Bearer tickToken` sau `?key=` |
| `GET/POST cluster/control` | sesiune Shield cu `cluster.manage` + CSRF, sau cheia clusterului cât `controlByKey = true` |
| `GET cluster/api/status` | token Shield cu scopul și permisiunea `cluster.manage` |
| `POST cluster/api/{promote,resync,seed,verify,files}` | la fel |
| `GET cluster/health` | publică; răspunde doar `ok` sau `unavailable` |
| `GET cluster/balance/{ping,start,worker}` | publice; există doar cu `balance = true` |

Corpul cererilor dintre noduri este semnat împreună cu expeditorul, destinatarul și ora
și poate fi comprimat (`X-Cluster-Encoding: gzip`).
