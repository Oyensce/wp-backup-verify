# AGENTS.md

Standards for this repository. The full standard is the `oyensce-code-standards`
skill; this file is the short version that applies to every change here.

## Rules

- One problem = one issue = one branch = one pull request, with tests.
- PHP >= 8.3, `declare(strict_types=1)` everywhere, PER-CS style, PHPStan
  level max, PHPUnit with warnings and notices failing the suite.
- A damaged backup reported as PASS is the most serious bug class. Results are
  PASS, FAIL, or UNKNOWN with a reason and a list of what was not checked.
  `verify` never claims a backup will restore; only a successful drill may.
- A new backup format is done only with a real-format fixture (dummy data) and
  tests. Without a fixture the format stays UNKNOWN.
- Backups are secret and untrusted: read originals read-only, never run backup
  PHP on the host, never put real backups, dumps, credentials, or personal
  data in code, fixtures, issues, logs, or reports.
- No dead code, no unused abstraction, no swallowed errors: every failure is a
  finding with a reason or is rethrown with context.
- Comments explain why, not what the next line does.
- Markdown: short, real example output, honest limits, no emoji, no slogans.
  Real brand logos only; badges are plain HTML.
- Branch names: `fix/...`, `feat/...`, `docs/...`, `refactor/...`, lowercase
  with hyphens, no dates. Commit messages are short imperative sentences.
- No daily merge limit (the owner revoked it on 2026-12-29). Merge only
  finished pull requests with green CI and a re-read diff, one at a time,
  checking main CI is green between merges. Never add merges for badges.
- Without the owner's permission: no posting or commenting on other people's
  repositories, no new release, no visibility or settings change, no fake
  co-authors, no star trading.

## Before merging

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse
PHP_CS_FIXER_IGNORE_ENV=1 vendor/bin/php-cs-fixer fix --dry-run --diff
composer audit
```

Re-read the diff. Update docs and CHANGELOG when behavior changes.
