# Views

The control page uses the view named in `Config\Cluster::$views`. Copy
`src/Views/control.php` to `app/Views/cluster/control.php`, change it and point to it:

```php
public array $views = ['control' => 'cluster/control'];
```

Keep `csrf_field()`, the `key` field and the `name="action"` buttons in the form.
Variables passed in: `$message` and `$actions`. The texts live in
`Language/{en,ro}/Cluster.php` and can be overridden as in any CodeIgniter package.
