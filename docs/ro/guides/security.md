# Securitate

- Folosiți numai HTTPS: cererile dintre noduri sunt semnate, nu criptate.
- `clusterKey` dă control total. Dacă se scurge, schimbați-o pe toate nodurile.
- Cât `controlByKey = true`, formularul gol al paginii de control este public. Puneți
  `false` după crearea administratorului.
- După prea multe chei greșite de la aceeași adresă, pagina de control răspunde 429 un minut.
- Nu lăsați `adminPassword` în `.env` după crearea contului.
- `writable/` nu trebuie să fie accesibil din web: copiile și jurnalele salvate sunt necriptate.

## Filtrul CSRF al aplicației

Cererile dintre noduri și cele cu token API nu au formular din care să vină un token
CSRF. Gateway-ul scoate filtrul `csrf` pentru rutele `cluster/*` (în afară de pagina de
control), deci îl puteți activa global în aplicație.

Protecția fiecărei rute este în [Rute](../references/routes.md).
