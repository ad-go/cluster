# Runtime settings

The options of [file synchronisation](../guides/files.md) can be changed at runtime too.

Three gateway options are read with `setting()` and can be changed without uploading
files. They are saved on the primary and replicated:

```php
setting('Cluster.localPaths', ['/', 'products*']);
setting('Cluster.spread', true);
setting('Cluster.maxForwards', 3);
```

Going back to `.env` or `Config\Cluster`:

```php
service('settings')->forget('Cluster.localPaths');
```

On the control page, the `localPaths` field and the **Save localPaths** button do the
same; an empty field forgets the saved value.
