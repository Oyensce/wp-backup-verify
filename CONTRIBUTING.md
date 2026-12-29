# Contributing

Issues and pull requests are welcome. Keep changes small: one problem, one
branch, one pull request, tests included.

## Setup

Requirements: PHP 8.3 or newer with ext-json and ext-zlib. ext-zip is needed
only for `--password-file`. Docker is needed only for `drill` and its tests.

```bash
git clone https://github.com/Oyensce/wp-backup-verify.git
cd wp-backup-verify
composer install
php bin/wp-backup-verify --help
php bin/wp-backup-verify doctor
```

There are no third-party runtime packages; Composer installs the development
tools (PHPUnit, PHPStan, PHP-CS-Fixer) only.

To build the single-file PHAR and try it from a clean folder:

```bash
php -d phar.readonly=0 tools/build-phar.php wp-backup-verify.phar
mkdir /tmp/phar-check && cp wp-backup-verify.phar /tmp/phar-check/
cd /tmp/phar-check && php wp-backup-verify.phar --version
```

## Tests and checks

Run all of these before sending a pull request; CI runs the same checks on
PHP 8.3 to 8.6, plus a PHAR build and Docker drill jobs:

```bash
vendor/bin/phpunit
vendor/bin/phpstan analyse
PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer fix --dry-run --diff
composer audit
```

A change that fixes a bug or adds a rule needs a test that fails without the
change and passes with it. New rules and new backup formats have their own
guides: [docs/adding-a-rule.md](docs/adding-a-rule.md) and
[docs/adding-a-format.md](docs/adding-a-format.md).

## Test data and safety

Test data must be dummy data you invented. Never attach a real backup, a real
database dump, real credentials, or a real site's files to an issue or pull
request, and never commit them. Backups are secret and untrusted input:
originals stay read-only, nothing is uploaded, backup PHP is never executed on
the host, and reports carry table names and counts, never row data, password
hashes, or `wp-config.php` contents.

A damaged backup reported as PASS is the most serious bug class in this
project. If you find one, say so in the issue title, with a dummy fixture that
reproduces it. Security problems go through GitHub security advisories on
this repository instead of a public issue; see [SECURITY.md](SECURITY.md).

Status honesty is part of the design: a check that could not run is reported
as not checked or UNKNOWN, never as PASS. Do not weaken that in a change.

## Pull requests

- For anything larger than a small fix, open an issue first so the approach
  can be agreed before you spend time on code. Issues labelled
  `good first issue` are a good place to start; comment on one before you
  begin so two people do not do the same work.
- Branch from `main`, one problem per branch and pull request. Unrelated
  cleanups belong in their own pull request.
- Write a plain title that says what changes, and a description that says
  why, what you tested, and the exact commands you ran with their results.
  Link the issue the pull request closes.
- Update the documentation and `CHANGELOG.md` (Unreleased section) when
  behaviour, options, rules, or output change. Run every example you add or
  change exactly as written.
- Keep the checks above green. The maintainer reviews and merges; a green
  branch is not merged until the maintainer says so.

## Co-authors

Credit follows real work. A `Co-authored-by:` trailer may be added only for a
person who actually contributed to that change — code, tests, design, or
review that shaped it — and only with that person's permission, using the
name and email address they provide for that purpose. Do not add co-authors
who did not contribute, and do not add yourself to someone else's commit
without their agreement. Pair work is welcome: when two people genuinely
build a change together, say so in the pull request description and credit
both.

## Licence

This project is MIT licensed. By sending a pull request you agree that your
contribution is licensed under the same terms.
