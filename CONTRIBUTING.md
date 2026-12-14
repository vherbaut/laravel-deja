# Contributing

Thanks for helping with laravel-deja. Bug reports, fixes and ideas are welcome.

## Reporting a bug

Open an issue with the Laravel and PHP versions, the store driver, and the smallest route or test that shows the problem. Report security issues privately, as described in [SECURITY.md](SECURITY.md).

## Working on the code

```bash
git clone https://github.com/vherbaut/laravel-deja.git
cd laravel-deja
composer install
composer test
```

`composer test` runs everything the CI runs: Pint, Rector, PHPStan at level max, 100% type coverage and the Pest suite. Run `composer lint` and `composer refactor` to fix style and refactoring issues before testing.

### Services

Store and concurrency tests run against real MySQL, PostgreSQL and Redis servers when they are reachable, and are skipped otherwise. Point the suite to your servers with these variables:

| Variable | Default |
| --- | --- |
| `DEJA_MYSQL_HOST`, `DEJA_MYSQL_PORT` | `127.0.0.1`, `3306` |
| `DEJA_MYSQL_DATABASE`, `DEJA_MYSQL_USERNAME`, `DEJA_MYSQL_PASSWORD` | `deja_testing`, `root`, empty |
| `DEJA_PGSQL_HOST`, `DEJA_PGSQL_PORT` | `127.0.0.1`, `5432` |
| `DEJA_PGSQL_DATABASE`, `DEJA_PGSQL_USERNAME`, `DEJA_PGSQL_PASSWORD` | `deja_testing`, `postgres`, `postgres` |
| `DEJA_REDIS_HOST`, `DEJA_REDIS_PORT`, `DEJA_REDIS_DATABASE` | `127.0.0.1`, `6379`, `15` |

Set `DEJA_REQUIRE_SERVICES=1` to fail instead of skipping, as the CI does. The Redis tests write to database 15 under a random key prefix, and the database tests drop and recreate the `deja_keys` table.

## Guidelines

* Write a failing test first, then the fix.
* Every class is `final`, and `readonly` when it can be. Every file declares `strict_types`.
* Every method has a docblock with a description, `@param` and `@return`.
* Route options must stay plain values: no closures, so `route:cache` keeps working.
* A change to the store contract must pass `IdempotencyStoreContract` and the shared store tests on every driver.
* Do not use dashes as punctuation in documentation or messages.

## Pull requests

Branch from `develop` and open the pull request against `develop`. Use [Conventional Commits](https://www.conventionalcommits.org) (`feat:`, `fix:`, `docs:`, `test:`, `chore:`), one logical change per commit. Update the README and the CHANGELOG when behaviour changes.
