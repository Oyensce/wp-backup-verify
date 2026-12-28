# wp-backup-verify

Checks whether a WordPress backup is complete and undamaged, without restoring it over a live site.

Backups fail silently: the dashboard shows success, and the broken archive is found on the day it is needed. This tool reads the backup set you already have and says PASS, FAIL, or UNKNOWN, with reasons and a list of what was not checked.

## Demo

Real output from a dummy UpdraftPlus set built by the test fixtures:

```text
$ php wp-backup-verify.phar verify backups
wp-backup-verify verify: backup_2026-01-01-1200_DummySite_abc123def456 (format: updraftplus)
[PASS] components: all required components present: db, plugins, themes, uploads, others
[PASS] database backup_2026-01-01-1200_DummySite_abc123def456-db.gz: 11 tables, core tables present, dump ends cleanly, 0 MiB of SQL read
[PASS] others archive backup_2026-01-01-1200_DummySite_abc123def456-others.zip: 2 files read and CRC-verified, 0 MiB uncompressed
[PASS] plugins archive backup_2026-01-01-1200_DummySite_abc123def456-plugins.zip: 1 files read and CRC-verified, 0 MiB uncompressed
[PASS] themes archive backup_2026-01-01-1200_DummySite_abc123def456-themes.zip: 1 files read and CRC-verified, 0 MiB uncompressed
[PASS] uploads archive backup_2026-01-01-1200_DummySite_abc123def456-uploads.zip: 1 files read and CRC-verified, 0 MiB uncompressed
[PASS] wp-config: wp-config.php is present in the set (contents not read into this report)
Not checked: whether the restored site runs: that is what the drill level tests
Not checked: plugin and theme code quality, malware, and data correctness inside rows
Result: PASS - the set is complete and undamaged as far as reading it can tell. This does not prove a restore will succeed; run drill for that.
```

## Install

Download `wp-backup-verify.phar` and `wp-backup-verify.phar.sha256` from the latest release, then:

```bash
sha256sum -c wp-backup-verify.phar.sha256
php wp-backup-verify.phar verify ./backups
```

Needs PHP 8.3 or newer with ext-json and ext-zlib. No WordPress install, no database, and no network are needed for `verify`.

Or build from a clone:

```bash
composer install
php -d phar.readonly=0 tools/build-phar.php wp-backup-verify.phar
php wp-backup-verify.phar verify ./backups
```

## Quick start

Put one UpdraftPlus backup set in a folder: the `-db.gz`, `-plugins.zip`, `-themes.zip`, `-uploads.zip`, and `-others.zip` files from one run, including split parts such as `-uploads2.zip`.

```bash
php wp-backup-verify.phar verify ./backups
php wp-backup-verify.phar verify ./backups --json
php wp-backup-verify.phar drill ./backups
```

`verify` reads only: component completeness, split-part gaps, archive damage and truncation, CRC of every file, path traversal and symlink entries, compression-ratio limits, database dump completeness, core WordPress tables, and wp-config presence.

`drill` restores the set into throwaway Docker containers on an internal network with no internet, imports the database, checks the site answers, then deletes the containers and the extracted copy. Email, cron, and external requests are disabled in the drill. Needs Docker.

## Options

| Option | Meaning |
|---|---|
| `--json` | Machine-readable report |
| `--format=text` | Default text report |
| `--help` | Show help |
| `--version` | Show the version |

Exit codes: 0 PASS, 1 FAIL, 2 bad input or option, 3 UNKNOWN.

## Limits, stated plainly

- Only UpdraftPlus sets are verified in this version. All-in-One WP Migration `.wpress`, Duplicator `.daf` and installer pairs, and anything unrecognized report UNKNOWN, never PASS.
- `verify` cannot prove a restore will succeed. Only a successful `drill` supports that claim, and only for what it tested: database import and the homepage answering.
- Encrypted database files (`.gz.crypt`) and encrypted zip entries report UNKNOWN.
- ZIP64 archives are not supported yet and report FAIL with that reason.
- Backups are treated as secret and untrusted: originals are only read, nothing is uploaded, there is no telemetry and no AI, and reports contain table names and counts, never row data, password hashes, or wp-config contents.
- A PASS is not a malware scan and does not judge plugin or theme code.

## Documentation

- [Usage](docs/usage.md)
- [Architecture](docs/architecture.md)
- [Design](docs/design.md)
- [Research](docs/research.md)
- [Troubleshooting](docs/troubleshooting.md)

## License

MIT. See [LICENSE](LICENSE).
