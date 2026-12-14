# Contributing

## Development

Lint, static analysis and tests must give the same result on every machine, so both the development tools and the WordPress copy they run against are pinned:

- `composer.lock` locks the development tools (PHPUnit, PHPStan, PHP_CodeSniffer, the WordPress stubs and their extensions). It covers development only; the shipped bundle in `dependencies/` has its own lock.
- `composer run setup` installs a fixed WordPress release and its test library into `.cache/`, which `phpstan.neon` scans and the tests load. The release matches the minor version of the locked `php-stubs/wordpress-stubs`.

### Set up

The tests need a MySQL or MariaDB server. Setup writes its settings into the test library's config:

```sh
composer install
composer run setup -- --db-host=<host> --db-name=<name> --db-user=<user> --db-pass=<pass>
```

Arguments after `--` go to `themeplate setup`. It creates the database unless it exists; pass `--db-creation=false` to skip that, for a database that already exists or when only lint and analyse will run, which do not need a database.

Setup keeps an existing `.cache/` as it is, even when it holds another WordPress version or other database settings. Delete `.cache/` before running setup on a machine that ran it before, or after the pin changes.

### Lint, analyse and test

```sh
composer run lint
composer run analyse
composer run test
```

The tests drop and recreate the WordPress tables in the configured database on every run, so give them a database of their own.

The plugin also runs on a WordPress network, where a site administrator does not hold every capability that a single-site administrator does: `unfiltered_html`, and `activate_plugins` unless the network enables the Plugins menu for site administrators, belong to the super admin. Run the tests as a network too whenever you touch code that checks a capability:

```sh
WP_MULTISITE=1 composer run test
```

Both runs use the same database. A test that is only meaningful on one of the two skips itself on the other.

Use `composer install`, never `composer update`, for day-to-day work, so the locked tools stay in place.

### Continuous integration

The `Checks` workflow (`.github/workflows/checks.yml`) runs on every pull request to `main`, on every push to `main`, and on demand. It has one job per PHP version, each with a MariaDB service container, plus the multisite jobs below. Each job from PHP 8.2 up runs `composer install` from the lock and `composer run setup` against that database, then:

- `composer run lint` and `composer run analyse` on PHP 8.2 and 8.6 only. Their results come from configuration, not from the PHP that runs them: PHPStan analyses for the `config.platform.php` version in `composer.json`, and PHPCompatibility checks the `testVersion` in `phpcs.xml`. The newest PHP is there to catch the tools themselves breaking on a new release.
- `composer run test` on PHP 8.2, 8.3, 8.4, 8.5 and 8.6, every released minor version that `composer.json` allows.

Two more jobs, `PHP 8.2 multisite` and `PHP 8.6 multisite`, run `composer run test` as a WordPress network (`WP_MULTISITE: 1`). They skip lint and analyse, which do not depend on it. Those are the oldest and the newest supported PHP versions, the same pair that runs lint and analyse. Keeping a network run in CI stops the capability checks from regressing unseen, for the cost of two more jobs per run.

#### PHP 7.4

The plugin requires PHP 8.2, because the bundled framework does. A PHP 7.4 site can still load its files: an update installed without WordPress's PHP check (a manual upload, a restored copy) runs `cardanopress.php`, and other CardanoPress plugins look up `PBWebDev\CardanoPress\Blockfrost` and `PBWebDev\CardanoPress\Admin` through their own autoloaders before they decide whether the core is ready. So `cardanopress.php` stops below PHP 8.2 with an admin notice and defines nothing else, and the plugin's own code keeps to PHP 7.4 syntax (`testVersion` `7.4-` in `phpcs.xml`), calling the framework's PHP 8.2 code only from method bodies.

The `PHP 7.4` job installs the tools on PHP 8.2, switches to PHP 7.4, checks that it runs on 7.4, and runs only `php tests/smoke74.php`. The script needs neither WordPress nor PHPUnit. It checks that `cardanopress.php` returns early with its notice and leaves `cardanoPress()` undefined, that the classes the other plugins look up load through the plugin-root manifests without any of the framework's `src/Chain/` files, that every class of the plugin loads, and that every PHP file of the plugin parses. Run it locally on PHP 7.4, or through `composer run smoke74` on a newer PHP, where it skips the PHP 7.4-only checks.

The jobs set PHP up with `shivammathur/setup-php`, which uses the development `php.ini` with `memory_limit=-1` and the latest Composer 2 release.

To read a result, open the pull request's checks, or the run under the repository's Actions tab. Each job is listed as `Checks / PHP <version>`, or `Checks / PHP <version> multisite`, and each step is labelled `Run <command>`, so a failed step is the command to rerun locally on that PHP version. From a terminal:

```sh
gh run list --workflow checks.yml --branch <branch>
gh run view <run-id> --log-failed
```

To rerun, use Re-run jobs on the run page, or `gh run rerun <run-id> --failed`. To run the workflow on a branch without a pull request, use Run workflow on the workflow's Actions page, or `gh workflow run checks.yml --ref <branch>`.

### Refresh the tools and the WordPress pin

Refresh both in the same change:

1. Run `composer update`.
2. Read the locked stubs version with `composer show php-stubs/wordpress-stubs`.
3. In the `setup` script in `composer.json`, set `--wp-version` to the latest WordPress `X.Y.Z` release of the same `X.Y` minor.
4. Delete `.cache/`, then run `composer run setup` with your database settings. Check that `.cache/wordpress/wp-includes/version.php` reports the pinned version: setup matches it as a prefix against the releases wordpress.org currently offers, so a pin such as `6.9.1` could install `6.9.12`.
5. Run `composer run lint`, `composer run analyse` and `composer run test`.
6. Commit `composer.json` and `composer.lock` together.

`composer.json` holds PHPUnit at `^9.6`. On the PHP 8.2 platform, `themeplate/tester` would otherwise let the update move it to PHPUnit 11, which deprecates the suite's `@dataProvider` annotations on non-static methods. Moving to PHPUnit 11 is a change of its own.

`composer update` needs the advisory waiver in `composer.json` (`config.audit.ignore`). `coenjacobs/mozart` 0.7.1 requires `league/flysystem` 1.x, and Composer blocks every 1.x release for advisory `PKSA-w9tt-7782-78jx`, which has no fixed 1.x release. Mozart is a development-only build tool and flysystem is never shipped. The waiver is limited to that one advisory, and to blocking only (`"apply": "block"`): security blocking stays on for every other advisory, and `composer audit` still reports this one. Installing from the lock does not need the waiver.

Keep the waiver in the `audit.ignore` form, and add no `policy.advisories` key. Once that key is set, Composer ignores the `audit` advisory settings. Composer 2.11 and later also include the `policy` block in the lock's content hash while 2.10 does not, so a lock written on one would show as out of date on the other. Remove the waiver once mozart no longer needs flysystem 1.x.
