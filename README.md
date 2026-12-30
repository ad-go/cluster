# Cluster for CodeIgniter 4

Three ordinary LAMP hosting accounts, FTP only, working as one system: a gateway in PHP,
visitor balancing, database replication, file synchronisation and automatic failover. An unofficial package
built on Shield, Settings, Tasks and Queue.

*Trei hostinguri LAMP obișnuite, doar cu FTP, puse să lucreze ca un singur sistem.*

## Documentation

| | English | Română |
|---|---|---|
| Installation | [docs/en](docs/en/getting_started/install.md) | [docs/ro](docs/ro/getting_started/install.md) |
| Setup from the browser | [docs/en](docs/en/quick_start_guide/browser_setup.md) | [docs/ro](docs/ro/quick_start_guide/browser_setup.md) |
| First cluster, step by step | [docs/en](docs/en/quick_start_guide/first_cluster.md) | [docs/ro](docs/ro/quick_start_guide/first_cluster.md) |
| Configuration | [docs/en](docs/en/getting_started/configuration.md) | [docs/ro](docs/ro/getting_started/configuration.md) |
| Replicating the whole database | [docs/en](docs/en/quick_start_guide/replicating_data.md) | [docs/ro](docs/ro/quick_start_guide/replicating_data.md) |
| Synchronising files | [docs/en](docs/en/guides/files.md) | [docs/ro](docs/ro/guides/files.md) |
| Balancing visitors | [docs/en](docs/en/guides/balancing.md) | [docs/ro](docs/ro/guides/balancing.md) |
| Limitations | [docs/en](docs/en/limitations.md) | [docs/ro](docs/ro/limitations.md) |

The HTML version needs `mkdocs-material`:

```sh
mkdocs build -f mkdocs.yml        # Romanian, into site/
mkdocs build -f mkdocs.en.yml     # English, into site/en/ (build it second)
```
