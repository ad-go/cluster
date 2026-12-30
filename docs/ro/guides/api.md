# API de administrare

Rutele `cluster/api/*` cer un token Shield al unui utilizator cu permisiunea `cluster.manage`,
generat cu scopul `cluster.manage`. Fiecare nod răspunde pentru sine.

Tokenul se creează din pagina de control, pe primar (se afișează o singură dată):

```sh
curl -H "Authorization: Bearer $TOKEN" https://n1.example.com/cluster/api/status
```

## Endpointuri

| Cerere | Răspuns |
|---|---|
| `GET cluster/api/status` | 200, starea nodului și a vecinilor |
| `POST cluster/api/promote` | 200, sau 409 cu lista `problems` |
| `POST cluster/api/resync` | 202, pus în coadă (pe replică) |
| `POST cluster/api/seed` | 202, pus în coadă (pe primar) |
| `POST cluster/api/verify` | 202, pus în coadă (pe primar) |
| `POST cluster/api/files` | 202, sincronizarea fișierelor pusă în coadă |

Fără token: 401. Fără permisiune: 403.
