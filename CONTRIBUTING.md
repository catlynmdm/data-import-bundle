# Contributing

Thanks for helping. Bug reports and pull requests are welcome at
https://github.com/catlynmdm/data-import-bundle.

## Before you open a pull request

- One change per pull request, with a short description of what and why.
- Add or update a test when you change behaviour. A new operator or target needs unit tests for the values it accepts
  and the messages it refuses others with.
- Messages that editors see (refused rows, template problems) are short sentences that say what is wrong and, where
  possible, what to do. Look at the existing ones.
- Never commit real import files or customer data. Tests build their own files.
- Contributions are accepted under the GNU General Public License version 3.

## Run the checks locally

The unit tests need no database:

```bash
docker run --rm -it -v "$PWD":/app -w /app catlynmdm/php:8.5 composer install
docker run --rm -it -v "$PWD":/app -w /app catlynmdm/php:8.5 vendor/bin/phpunit --testsuite unit
```

CI runs them on PHP 8.4 and 8.5, plus a PHP lint and a syntax check of the admin JavaScript.

## Integration tests

The integration tests import files into a real Catlyn project: they create their own classes (`DiBrand`,
`DiCategory`, `DiProduct`), a Classification Store, units and objects below `/DataImportTest`, and remove the objects
again. Use a development project, never one with real data.

1. In a Catlyn project, require the bundle from your checkout:

    ```json
    "repositories": [{"type": "path", "url": "../data-import-bundle"}]
    ```

    ```bash
    composer require catlyn/data-import-bundle:@dev
    bin/console catlyn:bundle:install CatlynDataImportBundle
    ```

2. The tests use the kernel's test container, and download photos from a web server on 127.0.0.1, which the bundle
   refuses by default. Enable both in the environment you run the tests in, e.g.
   `config/packages/dev/test_container.yaml`:

    ```yaml
    framework:
        test: true

    catlyn_data_import:
        allow_private_urls: true
    ```

3. Run PHPUnit from the project, with the bundle's configuration:

    ```bash
    APP_ENV=dev \
    CATLYN_TEST_AUTOLOAD=$PWD/vendor/autoload.php \
    CATLYN_PROJECT_ROOT=$PWD \
    vendor/bin/phpunit -c vendor/catlyn/data-import-bundle/phpunit.xml.dist
    ```

    In Docker, run the same command in the PHP container, with the paths as the container sees them.

The Messenger tests read the `catlyn_data_import` transport themselves. A worker consuming the same transport at the
same time can take their messages, so stop it if those tests fail.

## Try the admin

After `assets:install --symlink --relative`, changes to `public/js` and `public/css` show after a reload of the
Data Import tab, without a cache clear.
