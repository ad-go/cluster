# Instalare din browser

`cluster-setup.php` este un singur fișier care instalează primul nod, adaugă apoi nodurile
următoare, câte unul, și arată starea tuturor. `php spark cluster:setup` îl pune în
`public/`; îl găsiți și în `vendor/ci4-cluster/cluster/setup/`.

!!! warning
    Scriptul a fost încercat doar local, cu serverul PHP încorporat și un server FTP de test.

## Primul nod

1. Pregătiți aplicația pe calculatorul vostru (vezi [Instalare](../getting_started/install.md),
   pasul 2) și urcați-o prin FTP pe primul hosting.
2. Deschideți `https://n1.example.com/cluster-setup.php`.
3. Completați formularul:

| Câmp | Ce puneți |
|---|---|
| Nume, adresa nodului | `n1` și adresa lui publică; devine și `app.baseURL` al nodului |
| Cheia clusterului | propusă de script; păstrați-o, este parola paginii |
| Cod de instalare | conținutul fișierului `writable/cluster-setup-code.txt`, citit prin FTP |
| Baza de date | datele bazei create în panou |

Codul de instalare dovedește că aveți acces la fișiere: fără el, oricine ar ajunge primul
la pagină ar putea instala. Fișierul dispare după instalare.

Dacă treceți la „Adresa nodului” un alt server decât cel pe care rulează scriptul, apare și
contul FTP: scriptul copiază atunci aplicația acolo. Așa puteți porni scriptul de pe
calculatorul vostru (`php -S localhost:8080 -t public`), fără să urcați manual fișierele.

## Adăugarea unui nod

Pe hostingul nou aveți nevoie de: adresa nodului îndreptată spre folderul `public` al
aplicației, o bază de date goală și un cont FTP. Apoi, pe pagina oricărui nod instalat:

1. completați numele (`n2`), adresa, baza de date și contul FTP ale nodului nou;
2. apăsați **Copiază și instalează**.

Scriptul:

1. verifică contul FTP și că folderul dat este cel servit de adresa nodului (urcă un fișier
   și îl cere înapoi prin HTTP);
2. copiază aplicația, în porții, cu bară de progres; dacă se oprește, apăsați din nou și
   continuă de unde a rămas;
3. scrie `.env` al nodului nou și îl instalează;
4. anunță celelalte noduri.

Nodul nou pornește gol și primește de la primar o copie completă a datelor. Scriptul este
copiat și el, deci următorul nod se poate adăuga de pe oricare.

Nodurile se adaugă câte unul și doar când toate cele existente răspund și au aceeași
listă de noduri.

Un server care nu poate fi accesat din internet intră în cluster de pe pagina lui: vezi
[Nod în spatele unui NAT](../guides/nat.md).

## Monitorizare

După instalare, pagina arată pentru fiecare nod rolul, starea de sincronizare, poziția în
jurnal, sănătatea, coada și ultimul tick, și avertizează când nu există exact un primar
sau când listele de noduri diferă.

Cât pagina e deschisă, ea rulează și lucrul periodic al nodurilor, deci un nod nou ajunge
la zi fără cron. Pentru funcționarea obișnuită aveți nevoie în continuare de tick-ul din
minut în minut; adresele sunt afișate în pagină.

## Oprirea și pornirea unui nod

**Oprește** scoate un nod din lucru fără să îl scoată din cluster, de exemplu pentru întreținere:

- nodul nu mai primește date, nu votează și răspunde vizitatorilor cu 503. Setarea este
  `cluster.stopped = true` în `.env` al lui. Pagina de administrare merge mai departe pe el;
- dacă este primar, întâi îi ia locul o replică la zi, fără scrieri pierdute;
- este refuzată dacă nodurile rămase, pornite și la zi, nu mai fac majoritatea. Din trei noduri
  se poate opri unul; cât este oprit, căderea altuia blochează scrierile.

**Pornește** îl readuce: ia din jurnal ce a pierdut sau, după o oprire lungă, o copie completă.

**Fă primar** mută rolul de primar pe o replică la zi, cu acordul primarului de acum.

## Editarea unui nod

**Editează** schimbă adresa și baza de date. Numele rămâne: după el îl cunosc celelalte noduri.

- **Adresa** nouă trebuie să ducă deja la acest nod, cu scriptul accesibil acolo. Este scrisă apoi
  pe toate nodurile și în `app.baseURL` al lui.
- **Baza de date** este încercată întâi de pe acel nod. Se acceptă aceeași bază (alt server, utilizator
  sau parolă), o bază veche a acestui nod sau una goală, care primește o copie completă.
  Baza altui nod sau a altei aplicații este refuzată. Baza veche nu este ștearsă.
- Parola nu este afișată; lăsată goală, rămâne cea de acum.
- Primarul nu poate trece pe altă bază: faceți întâi alt nod primar.
- Un nod a cărui bază nu răspunde apare cu eroarea lui și poate fi reparat tot de aici.

## Scoaterea unui nod

Butonul **Scoate** din dreptul unui nod îl scoate din cluster, de pe pagina oricărui nod:

- ceilalți îl șterg din lista lor (`cluster.nodes` în `.env`);
- nodul scos nu mai primește date. Își păstrează fișierele și baza de date, fără triggere, și
  devine o aplicație de sine stătătoare: opriți-l sau schimbați-i adresa, altfel vizitatorii
  lui scriu date pe care clusterul nu le vede;
- un nod căzut poate fi scos și el. Dacă repornește, ceilalți îi refuză cererile;
- primarul nu poate fi scos: faceți întâi alt nod primar.

Ca să revină, adăugați-l din nou cu formularul. Datele lui sunt înlocuite cu ale clusterului.

## Securitate

- După instalare, pagina cere cheia clusterului; după 5 chei greșite refuză câteva minute.
- Parolele FTP sunt folosite doar pentru copiere și nu se păstrează. Parola bazei de date
  ajunge în `.env` al nodului ei.
- Folosiți HTTPS. Dacă nu mai aveți nevoie de pagină, ștergeți fișierul din `public/`.

## Limite

- Folderul public trebuie să fie direct în folderul aplicației (structura standard).
- Se copiază codul, nu și datele din `writable/` (sesiuni, fișiere încărcate, jurnale).
  Cu [sincronizarea fișierelor](../guides/files.md) pornită, ele ajung apoi singure pe nodul nou.
- Mii de fișiere prin FTP durează câteva minute pe o legătură obișnuită.

## Verificarea

Sub monitorizare, butonul **Verifică acum** (la fel: butonul din `cluster/control` și
`php spark cluster:check`) arată, pentru fiecare nod și pentru cluster:

| Ce | Cum |
|---|---|
| fiecare nod | PHP și extensii, baza de date, tabele InnoDB, blocarea rândului de stare, triggere sau observare în PHP, scriere în `writable` și `.env`, ultimul tick, cereri HTTP către celelalte noduri |
| la fel pe toate | versiunea PHP și a bazei, `sql_mode`, fusul orar, amprenta unui rând de probă, tabelele, ceasul |
| o scriere de probă | primarul creează tabela `cluster_selftest`, scrie un rând, întreabă fiecare replică dacă le are, apoi șterge tabela și întreabă din nou |

`✓` e în regulă, `✗` trebuie rezolvat, `!` merge, dar merită privit (de exemplu
observarea fără triggere). Rulați verificarea după instalarea fiecărui nod.
