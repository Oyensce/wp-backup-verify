<h1 align="center">wp-backup-verify</h1>

<p align="center">Checks whether a WordPress backup set is complete and undamaged, and can drill-restore it into throwaway Docker containers.</p>

<p align="center">
  <a href="https://www.php.net"><img alt="PHP 8.3+" src="https://img.shields.io/badge/PHP-8.3%2B-777bb4?style=flat"></a>
  <a href="LICENSE"><img alt="License: MIT" src="https://img.shields.io/badge/license-MIT-green?style=flat"></a>
  <a href="https://github.com/Oyensce/wp-backup-verify/releases/tag/v0.3.0"><img alt="Release v0.3.0" src="https://img.shields.io/badge/release-v0.3.0-blue?style=flat"></a>
</p>

<p align="center">
  <img src="docs/assets/php.svg" alt="PHP logo" title="PHP" width="44" height="44" hspace="10"> <img src="docs/assets/wordpress.svg" alt="WordPress logo" title="WordPress" width="44" height="44" hspace="10"> <img src="docs/assets/composer.svg" alt="Composer logo" title="Composer" width="44" height="44" hspace="10"> <img src="docs/assets/docker.svg" alt="Docker logo" title="Docker" width="44" height="44" hspace="10"> <img src="docs/assets/mysql.svg" alt="MySQL logo" title="MySQL" width="44" height="44" hspace="10"> <img src="docs/assets/mariadb.svg" alt="MariaDB logo" title="MariaDB" width="44" height="44" hspace="10"> <img src="docs/assets/github-actions.svg" alt="GitHub Actions logo" title="GitHub Actions" width="44" height="44" hspace="10">
</p>

<p align="center"><sub>PHP &middot; WordPress &middot; Composer &middot; Docker &middot; MySQL &middot; MariaDB &middot; GitHub Actions</sub></p>

## Example

```bash
php wp-backup-verify.phar verify /path/to/backups
```

Output from a dummy UpdraftPlus set, shortened in the middle:

![Terminal output of wp-backup-verify verify on a dummy UpdraftPlus set, ending in Result: PASS](docs/assets/terminal-example.png)

<details>
<summary>Text output</summary>

```text
wp-backup-verify verify: backup_2026-01-01-1200_DummySite_abc123def456 (format: updraftplus)
[PASS] SET001 Database component present: db component present (1 file(s))
[PASS] SET006 Split archive parts complete: split archive parts are complete
[PASS] ARC004 Entry CRC matches: every entry CRC matches
[PASS] SQL005 Core WordPress tables present: 12 tables, core WordPress tables present
[PASS] SQL009 Users table has no rows: 1 user row(s) in the dump
[PASS] FILE001 Active plugins present in the archive: 1 active plugin(s) present
...
Not checked: restore environment fit (ENV001-ENV008): no target environment in the config
Not checked: whether the restored site runs: that is what the drill level tests
Result: PASS - the set is complete and undamaged as far as reading it can tell. This does not prove a restore will succeed; run drill for that.
Duration: 0.02s
```

</details>

Exit code was 0. A damaged set exits 1, an unknown format exits 3.

## Installation

Requirements: PHP 8.3 or newer with ext-json and ext-zlib. ext-zip only for `--password-file`. Docker only for `drill`. Composer only for installing from source. Run `doctor` to check the machine.

Download the PHAR from the [v0.3.0 release](https://github.com/Oyensce/wp-backup-verify/releases/tag/v0.3.0) (preview):

```bash
curl -fLO https://github.com/Oyensce/wp-backup-verify/releases/download/v0.3.0/wp-backup-verify.phar
echo "e616667f9a5d0aee0fcdf4c19a7097d06b14d04ad47ec1353558c4369ae4f29e  wp-backup-verify.phar" | sha256sum -c -
php wp-backup-verify.phar --help
```

The checksum command prints `wp-backup-verify.phar: OK`. On macOS, run `shasum -a 256 wp-backup-verify.phar` and compare the result with `e616667f9a5d0aee0fcdf4c19a7097d06b14d04ad47ec1353558c4369ae4f29e`.

From source:

```bash
git clone https://github.com/Oyensce/wp-backup-verify.git
cd wp-backup-verify
composer install --no-dev
php bin/wp-backup-verify --help
```

As a single PHAR file, built from inside the clone folder:

```bash
php -d phar.readonly=0 tools/build-phar.php wp-backup-verify.phar
php wp-backup-verify.phar --help
```

The PHAR needs no Composer packages at runtime. Relative paths resolve from the folder you run it in.

## Quick start

Replace `path/to/backups` with the folder holding your backup set. The `drill` command needs Docker running; `verify` runs without Docker.

```bash
php wp-backup-verify.phar verify path/to/backups
php wp-backup-verify.phar drill path/to/backups
php wp-backup-verify.phar list path/to/backups
php wp-backup-verify.phar inspect path/to/backups
php wp-backup-verify.phar compare path/to/backups-a path/to/backups-b
php wp-backup-verify.phar report path/to/backups --output=report.html
php wp-backup-verify.phar rules
php wp-backup-verify.phar explain SET001
php wp-backup-verify.phar doctor
```

- 103 rules in seven groups: set completeness (SET), archive integrity (ARC), dangerous archives (SEC), SQL dump (SQL), files against database (FILE), restore environment fit (ENV), drill restore (DRL). `rules` lists them, `explain <ID>` describes one.
- Two levels. `verify` reads the set only. `drill` restores it into Docker containers with no internet, imports the database, and checks the site answers, then deletes everything.
- Status is PASS, FAIL, or UNKNOWN. A check that could not run is reported as not checked, never as PASS.
- Reports as text, JSON, a single HTML file, or JUnit XML for CI.
- Profiles (`quick`, `standard`, `deep`), `--only` and `--skip` per rule or group, `--fail-on` severity threshold.
- Archives and SQL are read as streams. The backup is treated as secret and untrusted: nothing is uploaded, and reports carry table names and counts, not row data, password hashes, or `wp-config.php` contents.

### What is checked, and what is not

Checked by `verify`: components present, split-part gaps, empty or duplicate files, archive headers, truncation, CRC of every entry, path traversal, symlinks, expansion limits, SQL dump structure and core tables, an administrator account, site URL options, active plugins and theme present in the archives, PHP files that do not parse (parsed, never executed on the host).

Not checked by `verify`: whether the restored site actually runs. That is the drill level. Also not checked: plugin and theme code quality, malware, and whether the data inside rows is correct. WordPress core and `wp-config.php` are checked only when they are in the set; UpdraftPlus free backups normally do not include them, and their absence is not a failure.

### Supported formats

UpdraftPlus backup sets and All-in-One WP Migration `.wpress` archives. Duplicator sets are recognized and reported as UNKNOWN; they are not verified in this version. An unrecognized folder is also UNKNOWN, never PASS.

## Options

| Option |Meaning |
|---|---|
| `--json` | Machine-readable report, same as `--format=json` |
| `--format=text\|json\|html\|junit` | Report format |
| `--output=<file>` | Write the report to a file |
| `--config=<file>` | JSON config: profile, rules, target environment |
| `--password-file=<file>` | File holding the archive password. The password is never printed |
| `--fail-on=critical\|warning\|info` | Lowest severity that fails the run |
| `--profile=quick\|standard\|deep` | How much to check |
| `--only=SET,ARC001` | Run only these rules or groups |
| `--skip=SET009` | Skip these rules or groups |
| `--max-size=2G` | Fail files larger than this |
| `--quiet` | Print only the result line |
| `--no-color` | Accepted; output never uses color |
| `--help` | Show help |
| `--version` | Show the version |

Configuration is a JSON file. See [examples/config.json](examples/config.json), [docs/rules.md](docs/rules.md), and [docs/report-schema.md](docs/report-schema.md).

A JSON config file sets the profile and the target environment the ENV rules compare against. Without a target, ENV rules are listed as not checked. Unknown keys are rejected.

```json
{
  "profile": "standard",
  "failOn": "warning",
  "target": {
    "phpVersion": "8.3",
    "wordpressVersion": "6.8",
    "mysqlVersion": "8.4",
    "siteUrl": "https://example.com"
  }
}
```

## Exit codes

| Code | Meaning |
|---|---|
| 0 | PASS |
| 1 | FAIL |
| 2 | Bad input or option |
| 3 | UNKNOWN: unproven, for example an unknown format, encrypted parts, or Docker missing for drill |

Treat UNKNOWN as not verified in scripts.

## Documentation

- [Usage](docs/usage.md)
- [Rule catalog](docs/rules.md)
- [JSON report schema](docs/report-schema.md)
- [Architecture](docs/architecture.md)
- [Design](docs/design.md)
- [Troubleshooting](docs/troubleshooting.md)
- [Adding a rule](docs/adding-a-rule.md)
- [Adding a backup format](docs/adding-a-format.md)
- [Contributing](CONTRIBUTING.md)
- [Security policy](SECURITY.md)
- [Changelog](CHANGELOG.md)

## Security

`verify` is read-only and offline. It opens backup files, reads them, and writes nothing except a report file you ask for with `--output`. It is safe to run next to a live site.

`drill` needs Docker. PHP from the backup runs only inside drill containers, on an internal network with no internet and no published port. Mail, cron, and external requests are disabled. Containers, network, and the extracted copy are deleted afterwards, including on failure. The backup is treated as secret and untrusted: nothing is uploaded, and reports carry table names and counts, not row data, password hashes, or `wp-config.php` contents.

## Known limits

- UpdraftPlus sets and All-in-One WP Migration `.wpress` archives are verified at the verify level; drill supports UpdraftPlus only. Duplicator reports UNKNOWN.
- ZIP64 archives are read within the same entry-count and size limits as
  other archives. A damaged ZIP64 archive, a multi-disk archive, or one
  beyond those limits reports FAIL (ARC013).
- The contents of encrypted entries are not verified, even with a correct password. Only the password itself is checked.
- Drill proves the database imports and the site answers inside the container. It does not prove plugins behave correctly beyond that.
- Backup age is not judged. A complete backup from last year still passes `verify`; check the date yourself, or use `compare` against a newer set.

## License

MIT. See [LICENSE](LICENSE).
