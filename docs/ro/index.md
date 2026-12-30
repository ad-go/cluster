# Documentația Cluster

## Ce este Cluster?

Cluster este un pachet **neoficial** pentru CodeIgniter 4 care face trei hostinguri LAMP
obișnuite, cu acces doar prin FTP, să lucreze ca un singur sistem. Totul este PHP: nu
trebuie instalate programe pe server și nu este nevoie de SSH.

### Obiective

1. Să meargă pe hosting ieftin: PHP, MySQL, FTP și un cron prin URL.
2. Să folosească la maximum pachetele oficiale.
3. Să nu piardă tacit date: scrierile sunt confirmate de majoritate, iar diferențele sunt raportate.

### Funcții importante

- **Gateway în PHP**: orice nod primește cereri, scrierile ajung la primar.
- **Sincronizarea fișierelor**: codul și fișierele încărcate sunt ținute la fel pe toate nodurile.
- **Balansarea vizitatorilor**: fiecare browser ajunge la nodul care îi răspunde cel mai repede.
- **Replicarea întregii baze de date**, fără nimic de declarat: orice scriere, făcută cu orice, ajunge pe toate nodurile.
- **Failover automat** prin vot majoritar; promovare manuală tot prin vot.
- **Verificarea consistenței**: jurnal cu hash înlănțuit și sume de control.
- **Copie completă automată** pentru un nod rămas în urmă, reinstalat sau întors cu scrieri neconfirmate.
- **Operații lungi în porții**, reluate de unde au rămas.
- **Instalare din browser**: un singur script instalează primul nod, copiază aplicația pe
  următoarele prin FTP și monitorizează clusterul.
- Rute validate prin **Shield** și setări din **`.env`**.

### Pachetele folosite

| Pachet | La ce |
|---|---|
| [Shield](https://shield.codeigniter.com/) | conturi replicate, autentificarea rutelor, tokenuri API |
| [Settings](https://github.com/codeigniter4/settings) | opțiuni schimbate din mers, replicate |
| [Tasks](https://github.com/codeigniter4/tasks) | ciclul periodic |
| [Queue](https://github.com/codeigniter4/queue) | operațiile care pot eșua |

!!! warning "Stadiul pachetului"
    Este inspirat din Raft și din Galera, dar **nu implementează complet niciunul**. A fost
    încercat pe trei hostinguri reale, dar numai cu date puține; bazele mari și încărcarea nu sunt testate.
    Citiți [Limitările](limitations.md) înainte de producție.

### Licență

MIT.
