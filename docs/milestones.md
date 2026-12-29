# Milestones

## M1 core: Discovery, UpdraftPlus format, Archive, SET/ARC/SEC

Implemented rules: SET001-SET012, ARC001-ARC010, ARC012-ARC015, SEC001-SEC010,
plus SQL001, SQL002, SQL005 carried from the foundation.
Not implemented yet: ARC011 (password correctness; needs the password option
from M5), and every SQL, FILE, ENV, and DRL rule beyond the three above.
Backup age and size-drop checks are not implemented; SET012 covers an
unfinished log only.

What landed: multi-set discovery, a format-adapter interface, streaming zip,
gzip with trailer verification, and tar readers, an engine that aggregates
findings by severity (info findings never fail a set), a 103-rule catalog with
`rules` and `explain`, `list` and `inspect` commands, a damage generator for
fixtures, and deterministic parser fuzzing. Missing wp-config.php or core no
longer blocks PASS; both are reported as not checked, because UpdraftPlus
free sets normally omit them.

Limits at M1: ZIP64 reported ARC013 FAIL (read since the M6 ZIP64 work).
Encrypted entries report UNKNOWN.
Tar sets are recognized and checked for truncation and links, but not verified
as backup sets. Hardlinks cannot exist in zip; SEC004 applies to tar input.

Not tested locally: a real UpdraftPlus set from a live site (dummy fixtures
only, by design), archives near the size limits, and drill (unchanged in M1).

## M2 database: SQL tokenizer and SQL001-SQL025

Implemented: all of SQL001-SQL025. SQL024 only decides when core
version.php is in the set; otherwise it is reported not checked.
The analyzer streams statements with string and comment awareness and keeps
only structure: table names, row counts, and the siteurl, home,
active_plugins, template, stylesheet, and db_version options. Serialized
values are validated by a parser, never unserialized. Packet limit defaults
to 64 MiB and is configurable.

Limits: row counting parses INSERT tuples; exotic literals count as rows but
their values are not inspected. Invalid UTF-8 is detected per chunk, so a
multi-byte character split across a chunk boundary can false-positive on
very large dumps. Collations outside the known list report UNKNOWN.

Not tested locally: dumps from real mysqldump or UpdraftPlus on a live site,
and dumps larger than the statement cap.

## M3 file and environment fit: FILE001-FILE015, ENV001-ENV008

Implemented: all FILE and ENV rules. FILE compares the database against the
archives: active plugins and theme, parent theme, plugin and theme headers,
attachments, image variants, empty uploads, PHP parse checks (parsed with
the tokenizer, never executed), PHP in uploads, cache and nested archives,
empty required folders, and core/wp-config presence. Encrypted components
make the dependent FILE rules UNKNOWN instead of FAIL.
ENV only decides when a target environment is configured; without one it is
reported not checked. Unknown inputs (core version, dump server version)
report UNKNOWN per rule.

Limits: PHP parse checks cover files up to 256 KiB. Attachment checks use
_wp_attached_file metadata only. Extension fit checks a fixed usual list.

Not tested locally: child themes and drop-ins from real sites, multisite
file layout.

## M4 drill: DRL001-DRL018

Implemented: all DRL rules as findings in the drill report. The drill now
probes homepage, login, REST API, upgrade page, uploads path, PHP fatal
errors in the container log, theme asset references, outgoing access from
inside the web container, table count after import, and cleanup verified
after removal. CI drills against both MySQL 8.4 and MariaDB 11.4
(WP_BACKUP_VERIFY_DB_IMAGE selects the database image), asserts DRL007
PASS on the healthy dummy set on both, and asserts DRL007 FAIL on a
broken-installation dummy set whose active plugin throws when loaded.

Limits: WP-CLI is not in the WordPress web image, so DRL007 runs
`wp core is-installed` and `wp plugin list` in the pinned `wordpress:cli-3.0.1-php8.3` image
sharing the web container volumes on the internal network. PASS means
WP-CLI read the installation and reported it installed; a broken
installation is FAIL; if the pinned image cannot be pulled, DRL007 is
UNKNOWN and names the image, and the rest of the drill still runs.
DRL016 reports UNKNOWN when the homepage
does not reference theme assets. DRL005 counts tables after import; it does
not compare every row count against the dump. Homepage redirects count as
answering; the exact code is in the evidence.

Not tested locally: the drill itself needs Docker, which this machine does
not have. The plan and the no-Docker UNKNOWN path are unit tested; the full
drill is proven by the CI job, not locally.

## M5 reports, profiles, compare, documentation, PHAR

Implemented: text, JSON, HTML (single file, escaped, no external assets),
and JUnit reports; `compare`, `report`, and `doctor` commands; profiles
quick (structure only, CRC listed not checked), standard, and deep (adds a
size-drop check against the previous set); `--only`, `--skip`, `--fail-on`,
`--password-file` (ARC011, password never printed), `--max-size`,
`--output`, `--quiet`, `--no-color`, and a JSON config file with unknown
keys rejected. Guides for adding a format and a rule, a documented JSON
schema, and an example config.

All 103 catalog rules are implemented, with the stated limits: SQL024 and
ENV rules decide only with the data they need, DRL007 is UNKNOWN when the
pinned WP-CLI image cannot be pulled, ARC011 needs ext-zip to test a
password.

Memory: verifying a set with a 16 MiB incompressible upload entry keeps the
process peak within the test bound; archive and dump reading are streaming
with capped statement and entry buffers.

Not tested locally: drill against real Docker (CI covers MySQL and
MariaDB), real UpdraftPlus sets, and PHP 8.4/8.6 (CI matrix covers them).

Final local verification for M1-M5 (PHP 8.3.30 and 8.5.8):

```text
OK (45 tests, 525 assertions)          phpunit, both PHP versions
[OK] No errors                         phpstan level max
php-cs-fixer dry-run clean
secret scan clean
PHAR from an empty folder: version 0.2.0, healthy PASS exit 0,
broken FAIL exit 1, foreign UNKNOWN exit 3, rules, explain, doctor,
compare, HTML, JUnit, and JSON formats all exercised
```

Composer audit could not run locally (no composer binary on this machine);
it runs in CI on every push and pull request.
