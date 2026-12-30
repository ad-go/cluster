# Failover

## Automat

Primarul fără majoritate `leaseSeconds` (90 s) nu mai scrie. După `electionTimeout`
(150 s) de tăcere, o replică cere voturi; cine primește majoritatea devine primar, cu o
epocă nouă. Cu un tick pe minut, întreruperea scrierilor este de circa 3–5 minute.
Utilizatorii se autentifică din nou (sau automat, cu remember-me).

Cere cel puțin 3 noduri și `cluster.autoFailover = true`.

## Manual

Din pagina de control (**Fă acest nod primar**), prin API (`POST cluster/api/promote`) sau
`php spark cluster:promote`. Promovarea este refuzată dacă nodul e divergent sau în curs de
copiere, dacă un vecin este mai avansat sau dacă primarul răspunde. Altfel nodul cere
voturi, ca la alegerile automate: două promovări simultane nu pot produce doi primari.

Pagina `cluster-setup.php` mută rolul și cât timp primarul răspunde (**Fă primar**, **Oprește**):
primarul își trimite tot jurnalul, apoi votează replica.

`--force` sare peste verificări și peste vot și **poate pierde date**: celelalte noduri
se vor alinia la acest nod. Cu două noduri, promovarea manuală nu are cu cine vota și se
face direct.

## Fostul primar

Când revine, devine replică. Dacă avea scrieri pe care majoritatea nu le-a confirmat
(clientul a primit atunci 503), ia singur o copie completă de la noul primar. Jurnalul lui
vechi rămâne în `writable/cluster/discarded-*.jsonl`. Se oprește cu `cluster.autoResync = false`.

## Un nod blocat

Scrierile nu așteaptă nodurile de dincolo de majoritate, deci un nod care nu răspunde nu
le întârzie. Dacă însă două din trei noduri nu răspund, scrierile dau 503.
