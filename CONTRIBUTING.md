# Contributing

Issues and pull requests are welcome. Keep changes small: one problem, one branch, one pull request, tests included.

Run before sending:

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer fix --dry-run --diff
composer audit
```

Test data must be dummy data you invented. Never attach a real backup, a real database dump, or real credentials to an issue or pull request. A damaged backup reported as PASS is the most serious bug class; say so in the title.
