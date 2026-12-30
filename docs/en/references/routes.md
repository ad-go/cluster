# Routes

| Route | Protection |
|---|---|
| `POST cluster/{apply,status,vote,beat,snapshot,digest,files,check,wait}` | Shield's `cluster` authenticator: the node's signature in the `X-Cluster-Signature` header |
| `GET cluster/tick` | the same authenticator: `Bearer tickToken` or `?key=` |
| `GET/POST cluster/control` | a Shield session with `cluster.manage` + CSRF, or the cluster key while `controlByKey = true` |
| `GET cluster/api/status` | a Shield token with the `cluster.manage` scope and permission |
| `POST cluster/api/{promote,resync,seed,verify,files}` | the same |
| `GET cluster/health` | public; answers only `ok` or `unavailable` |
| `GET cluster/balance/{ping,start,worker}` | public; exist only with `balance = true` |

The body of requests between nodes is signed together with the sender, the recipient and
the time, and may be compressed (`X-Cluster-Encoding: gzip`).
