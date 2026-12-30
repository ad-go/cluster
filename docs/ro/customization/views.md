# Vizualizări

Pagina de control folosește vizualizarea din `Config\Cluster::$views`. Copiați
`src/Views/control.php` în `app/Views/cluster/control.php`, modificați-o și indicați-o:

```php
public array $views = ['control' => 'cluster/control'];
```

Păstrați în formular `csrf_field()`, câmpul `key` și butoanele `name="action"`.
Variabile primite: `$message` și `$actions`. Textele sunt în `Language/{en,ro}/Cluster.php`
și se suprascriu ca la orice pachet CodeIgniter.
