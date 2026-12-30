# Comenzi

Pentru dezvoltare locală sau hosting cu SSH. Fără SSH, folosiți pagina de control.

| Comandă | Ce face |
|---|---|
| `cluster:setup <nod>` | pregătește aplicația (după `shield:setup`) |
| `cluster:install` | migrează, configurează vecinii, stabilește rolul |
| `cluster:join <nod> <adresă>` | pe un server din spatele unui [NAT](../guides/nat.md): îl înscrie într-un cluster existent (baza goală) |
| `cluster:connect` | pe nodul din spatele unui NAT, din cron: lucrul periodic și conexiunile, cam un minut |
| `cluster:status` | starea nodului |
| `cluster:queue <sync\|seed\|resync\|verify\|files>` | pune un job în coadă: ciclul curent, datele existente (primar), copie completă (replică), comparare (primar), fișiere (`--force`: și ștergerile reținute) |
| `cluster:check` | verifică fiecare nod, le compară și urmărește o scriere de probă de la primar la replici |
| `cluster:promote [--force]` | face replica primar, prin vot; `--force` poate pierde date |
| `cluster:remove <nod>` | pe primar: scoate un nod din cluster (și din pagina de control, câmpul „Nod de scos”) |

```sh
php spark cluster:status
php spark tasks:run
```
