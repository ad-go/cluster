# Setări din mers

Opțiunile [sincronizării fișierelor](../guides/files.md) se pot schimba și ele din mers.

Trei opțiuni ale gateway-ului se citesc cu `setting()` și se pot schimba fără a urca fișiere.
Se salvează pe primar și se replică:

```php
setting('Cluster.localPaths', ['/', 'products*']);
setting('Cluster.spread', true);
setting('Cluster.maxForwards', 3);
```

Revenirea la `.env` sau `Config\Cluster`:

```php
service('settings')->forget('Cluster.localPaths');
```

În pagina de control, câmpul `localPaths` și butonul **Salvează localPaths** fac același
lucru; un câmp gol șterge valoarea salvată.
