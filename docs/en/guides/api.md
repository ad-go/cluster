# Administration API

The `cluster/api/*` routes need a Shield access token of a user with the `cluster.manage`
permission, generated with the `cluster.manage` scope. Each node answers for itself.

Create the token from the control page, on the primary (it is shown only once):

```sh
curl -H "Authorization: Bearer $TOKEN" https://n1.example.com/cluster/api/status
```

## Endpoints

| Request | Response |
|---|---|
| `GET cluster/api/status` | 200, state of the node and its peers |
| `POST cluster/api/promote` | 200, or 409 with a `problems` list |
| `POST cluster/api/resync` | 202, queued (on a replica) |
| `POST cluster/api/seed` | 202, queued (on the primary) |
| `POST cluster/api/verify` | 202, queued (on the primary) |
| `POST cluster/api/files` | 202, file synchronisation queued |

Without a token: 401. Without the permission: 403.
