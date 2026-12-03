# BadgerBackup testing

`composer test` runs the PHPUnit suite against the Local site that contains this plugin.

## Prerequisites

Install dependencies, including dev packages:

```bash
composer install
```

That puts PHPUnit under `vendor/`. Those directories are gitignored. Before committing, run `composer install --no-dev` so the tracked Composer autoload stays limited to production packages.

Start the site in Local so MySQL is running. The runner reads that site's `wp-config.php` and `~/.config/Local/sites.json` for the MySQL socket, the bundled `mysql` client, and the site PHP binary.

## Run

```bash
composer test
```

That will:

- Create `${DB_NAME}_test` in the site's MySQL and drop it when the suite finishes
- Install the WordPress test library from `wp-phpunit/wp-phpunit` (no Subversion)
- Download the WordPress version locked for `wp-phpunit/wp-phpunit` into the temp directory on first run
- Run `phpunit`

Install the suite without running tests:

```bash
composer run test-install
```

The site database is not modified.

## Adding tests

Put test classes in `tests/`. Extend `WP_UnitTestCase` and prefix methods with `test_`. `tests/bootstrap.php` is the suite bootstrap, not a test.
