# Installation and configuration

## Install

```bash
composer require catlyn/data-import-bundle
```

Add the bundle to `config/bundles.php`:

```php
return [
    // ...
    Catlyn\DataImportBundle\CatlynDataImportBundle::class => ['all' => true],
];
```

Install it. This creates the tables and the two permissions:

```bash
bin/console catlyn:bundle:install CatlynDataImportBundle
bin/console assets:install --symlink --relative
```

The routes load automatically. Reload the admin: **Data Import** is in the main menu.

Later versions bring their schema changes as Doctrine migrations. Run them as usual after an update:

```bash
bin/console doctrine:migrations:migrate --prefix='Catlyn\DataImportBundle\Migrations'
```

## Permissions

| Permission | Lets a user |
|---|---|
| Data Import: manage templates (`catlyn_data_import`) | create, change, copy, delete, export and import templates, and run them |
| Data Import: run imports (`catlyn_data_import_run`) | see templates, download their Excel sheet, upload a file, preview and run imports, see the run log |

Admins have both. On the **Permissions** tab of a template, imports can be limited to some users or roles. People with
the manage permission can always run them.

## Run a worker

Imports and image downloads run through Symfony Messenger on the transport `catlyn_data_import`. Keep a worker
running:

```bash
bin/console messenger:consume catlyn_data_import --time-limit=3600
```

In production, run it under supervisord or systemd so it restarts. Several workers can share the transport: a template
set to **parallel** processing then imports its batches at the same time.

Without a worker, runs stay at *Queued*. `bin/console catlyn:data-import:run <template> --file=<file>` imports in the
console without a worker.

## Schedules and cleanup

The Catlyn maintenance job (`bin/console catlyn:maintenance`, usually from cron every 5 minutes) starts templates whose
cron expression is due. It also removes old runs with their logs and files, keeping the last `keep_runs` per template.

## Configuration

Every option has a default. To change one, create `config/packages/catlyn_data_import.yaml`:

```yaml
catlyn_data_import:
    # Messenger transport of the imports and asset downloads.
    transport_dsn: 'doctrine://default?queue_name=catlyn_data_import'
    # Uploaded files, and a copy of the file of each run.
    storage_dir: '%kernel.project_dir%/var/catlyn-data-import'
    # Download images from URLs through Messenger (true) or during the import (false).
    assets_in_background: true
    # Runs kept per template, with their log and file.
    keep_runs: 30
    # Folders the source "File on the server" may read from. Paths elsewhere, also through links or "..", are
    # refused. An empty list turns that source off.
    source_dirs: ['%kernel.project_dir%/var/import']
    # Downloads (source URLs and images from URLs) from private, local and reserved addresses.
    allow_private_urls: false
```

### Files on the server and downloads

Anyone who may manage templates chooses where a template reads its file, and the rows of a file can name images to
download. So by default:

- a template reads files on the server only from `var/import`. Put the folders your files arrive in under
  `source_dirs`, for example `['%kernel.project_dir%/var/import', '/srv/exchange/supplier']`. Don't list a folder
  that holds configuration or secrets, such as the project folder itself;
- downloads refuse private, local and reserved addresses (`127.0.0.1`, `10.x`, `192.168.x`, `169.254.x`, `::1` …),
  also after a redirect. To import from a server in your own network, set `allow_private_urls: true`.

Use any Messenger transport, for example RabbitMQ:

```yaml
catlyn_data_import:
    transport_dsn: '%env(MESSENGER_TRANSPORT_DSN)%'
```

Log messages go to the Monolog channel `catlyn_data_import`.

## Uninstall

```bash
bin/console catlyn:bundle:uninstall CatlynDataImportBundle
```

This drops the bundle's tables, templates and run logs included. Export your templates first if you want to keep them:
`bin/console catlyn:data-import:export var/templates`.
