# Limitări

- Încercat pe trei hostinguri reale (Apache, HTTPS, MariaDB 11.4 și 10.5, MySQL 5.7), cu
  puține date. Netestat: baze mari, încărcare.
- Pe MySQL sub 8.0.1 și MariaDB sub 10.6, coada nu poate sări peste rândurile blocate: doi
  lucrători porniți deodată pot lua același job. Dacă porniți singuri `queue:work`, puneți
  `skipLocked` pe `false` în `Config/Queue.php`.
- O colație pe care un nod nu o are este înlocuită acolo cu cea mai apropiată; ordinea
  sortării poate diferi între noduri.
- Protecția anti-robot a hostingului poate bloca cererile dintre noduri sau copierea prin FTP;
  cereți trecerea adreselor nodurilor pe lista albă.
- Copia completă se scrie temporar pe primar în `writable/cluster/`, necriptată. O tabelă fără
  cheie primară, sau cu o cheie de alt fel decât numere întregi, zecimale, texte scurte și
  date, este citită într-o singură cerere; pe tabele mari poate depăși limita de timp.
- Verificarea datelor oprește scrierile cât citește o tabelă, pe rând pentru fiecare.
- Balansarea vizitatorilor a fost încercată doar local, cu Chromium; vezi și limitele ei în ghid.
- Adăugarea unui nod se face cu scriptul de instalare din browser, încercat și pe hosting real.
  Scoaterea unui nod din aceeași pagină a fost încercată doar local.
- Sumele de control presupun aceeași versiune de bază de date pe toate nodurile.
- Fără sincronizarea fișierelor (`files`), fișierele încărcate și sesiunile rămân pe nodul
  unde au fost create. Cu ea, ajung pe replici la ciclul următor, nu pe loc; funcția a fost
  încercată doar local. Cache-ul și jurnalele rămân mereu locale.
- Fără triggere (`capture = queries`): scrierile altor programe ajung pe replici abia la
  comparația periodică, replicile nu refuză scrierile directe, iar fiecare scriere costă o
  citire a întregii tabele.
- Cu triggere, `TRUNCATE` nu se replică.
- După o modificare de structură, alta decât coloane adăugate, toate rândurile acelei
  tabele sunt trimise din nou.
- Un nod scos revine doar adăugat din nou, cu datele înlocuite. Cu două
  noduri rămase, scrierile nu mai așteaptă confirmarea majorității.
- O tabelă fără cheie primară este citită toată la fiecare scriere în ea.
- Scrierile altor programe ajung pe replici la ciclul următor. Dacă primarul cade
  înainte, la revenire ia o copie completă, iar acele scrieri se pierd.
- Ștergerile în cascadă se bazează pe chei străine active și identice pe toate nodurile.
- Cu sesiuni în baza de date, tabela de sesiuni rămâne pe fiecare nod.
- Puțini workeri PHP înseamnă răspunsuri 503 la trafic simultan.
- Ceasurile nodurilor trebuie să meargă în același ritm; un salt de ceas poate scurta sau
  lungi `leaseSeconds`.
- Un [nod din spatele unui NAT](guides/nat.md) nu poate scrie cât este fără legătură. Funcția a fost
  încercată cu un singur astfel de nod (Windows, nginx), legat prin HTTPS la trei hostinguri reale, cu puține date.
- Nu există teste PHPUnit.
