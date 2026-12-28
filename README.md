# wp-backup-verify

Checks whether a WordPress backup is complete and undamaged, without restoring it over a live site.

Backups fail silently: the dashboard shows success, and the broken archive is found on the day it is needed. This tool reads the backup set you already have, rule by rule, and says PASS, FAIL, or UNKNOWN, with evidence, a fix for every finding, and a list of what was not checked.

## Demo

Real output from a dummy UpdraftPlus set built by the test fixtures, filtered to four rules:

```text
$ php wp-backup-verify.phar verify backups --only=SET001,ARC004,SQL005,FILE001
wp-backup-verify verify: backup_2026-01-01-1200_DummySite_abc123def456 (format: updraftplus)
[PASS] SET001 Database component present: db component present (1 file(s))
[PASS] ARC004 Entry CRC matches: every entry CRC matches
[PASS] SQL005 Core WordPress tables present: 12 tables, core WordPress tables present
[PASS] FILE001 Active plugins present in the archive: 1 active plugin(s) present
Not checked: backup log: no log file in the folder (SET011, SET012)
Not checked: archive password correctness (ARC011): no password was given
Not checked: tar structure (ARC006): UpdraftPlus sets carry no tar files
Not checked: hardlink entries (SEC004): zip archives do not carry hardlinks; tar files are checked when present
Not checked: database version against core (SQL024): core version.php or db_version option not in the set
Not checked: WordPress core files: not in the set, which is normal for UpdraftPlus free backups
Not checked: restore environment fit (ENV001-ENV008): no target environment in the config
Not checked: whether the restored site runs: that is what the drill level tests
Not checked: plugin and theme code quality, malware, and data correctness inside rows
Result: PASS - the set is complete and undamaged as far as reading it can tell. This does not prove a restore will succeed; run drill for that.
Duration: 0.01s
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

## Commands

```bash
php wp-backup-verify.phar verify ./backups            # rule-by-rule check, read only
php wp-backup-verify.phar drill ./backups             # real restore in throwaway Docker
php wp-backup-verify.phar list ./backups              # sets in a folder
php wp-backup-verify.phar inspect ./backups           # components and sizes
php wp-backup-verify.phar compare ./old ./new         # size, components, status
php wp-backup-verify.phar report ./backups --output=report.html
php wp-backup-verify.phar doctor                      # PHP, extensions, Docker
php wp-backup-verify.phar rules                       # every rule, implemented or not
php wp-backup-verify.phar explain SQL005              # one rule and its fix
```

`verify` runs 103 catalogued rules across set completeness (SET), archive integrity (ARC), archive safety (SEC), the database dump (SQL), files versus database (FILE), and restore environment fit (ENV, when a target is configured). See [docs/rules.md](docs/rules.md).

`drill` restores the set into throwaway Docker containers on an internal network with no internet, imports the database, probes the homepage, login, REST API, and uploads, checks for fatal errors and outgoing access, then deletes the containers and the extracted copy. Email, cron, and external requests are disabled in the drill. Needs Docker.

## Options

| Option | Meaning |
|---|---|
| `--format=text\|json\|html\|junit` | Report format |
| `--json` | Same as `--format=json` |
| `--output=<file>` | Write the report to a file |
| `--profile=quick\|standard\|deep` | Quick reads structure only; deep adds a size-drop check |
| `--only=SET,ARC001` / `--skip=SET009` | Select rules or domains |
| `--fail-on=critical\|warning\|info` | Severity that decides the result |
| `--config=<file>` | JSON config, see [examples/config.json](examples/config.json) |
| `--password-file=<file>` | File holding the archive password |
| `--max-size=2G` | Fail files larger than this |
| `--quiet` | Print only the result line |

Exit codes: 0 PASS, 1 FAIL, 2 bad input or option, 3 UNKNOWN.

## Limits, stated plainly

- Only UpdraftPlus sets are verified. All-in-One WP Migration `.wpress`, Duplicator `.daf` and installer pairs, tar files, and anything unrecognized report UNKNOWN, never PASS.
- `verify` cannot prove a restore will succeed. Only a successful `drill` supports that claim, and only for what it tested.
- UpdraftPlus free sets normally omit WordPress core and wp-config.php; their absence is reported as not checked, not as a failure.
- Encrypted database files (`.gz.crypt`) and encrypted zip entries report UNKNOWN. `--password-file` tests whether the password opens encrypted entries (needs ext-zip); their content is still not verified.
- ZIP64 archives report ARC013 FAIL.
- Environment fit (ENV) and database-versus-core version (SQL024) decide only when the needed data is configured or present; otherwise they are listed as not checked.
- Backups are treated as secret and untrusted: originals are only read, nothing is uploaded, there is no telemetry and no AI, backup PHP never runs on the host, and reports contain table names and counts, never row data, password hashes, or wp-config contents.
- A PASS is not a malware scan and does not judge plugin or theme code.

## Documentation

- [Usage](docs/usage.md)
- [Rule catalog](docs/rules.md)
- [Architecture](docs/architecture.md)
- [Design](docs/design.md)
- [Milestones](docs/milestones.md)
- [JSON report schema](docs/report-schema.md)
- [Adding a format](docs/adding-a-format.md)
- [Adding a rule](docs/adding-a-rule.md)
- [Research](docs/research.md)
- [Troubleshooting](docs/troubleshooting.md)

## License

MIT. See [LICENSE](LICENSE).
