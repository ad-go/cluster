# Monitorizare

## Ruta de sănătate

`GET cluster/health` este publică și spune doar da sau nu:

| Răspuns | Când |
|---|---|
| `200 ok` | primar cu majoritate, sau replică la zi |
| `503 unavailable` | primar fără majoritate, replică în urmă sau divergentă, nod neinstalat |

Folosiți-o în servicii de monitorizare și în verificările de sănătate ale DNS-ului.

## Stare detaliată

- Pagina de control, **Stare**: rol, `sync`, epocă, poziție, vecini și coada.
- `GET cluster/api/status` cu token (vezi [API](api.md)).
- `php spark cluster:status`, unde există linie de comandă.

## Evenimente

Pentru notificări, vezi [Evenimente și excepții](../references/events.md):
`cluster.promoted`, `cluster.diverged`, `cluster.quorumLost`.

## Jurnale

Mesajele pachetului încep cu `cluster:` în `writable/logs/`. Divergența și diferențele
de date sunt `critical`; eșecurile trecătoare (un nod care nu răspunde, un job reluat) sunt `warning`.
