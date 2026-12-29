# Changelog

## Unreleased

- `rules <unknown-group>` is bad input: it prints an error naming the valid
  groups to stderr and exits 2, instead of printing nothing and exiting 0.

- All-in-One WP Migration `.wpress` archives are verified: container
  structure and truncation, entry-name safety, `package.json`, and the
  `database.sql` dump with the same streaming analyzer. Drill remains
  UpdraftPlus only. Duplicator still reports UNKNOWN.

- Folder argument errors name the problem: a missing path says it does
  not exist and a file path says it is not a folder, instead of asking
  for the folder argument again. Exit code stays 2.

## 0.3.0

- DRL007 runs WP-CLI from the pinned `wordpress:cli-3.0.1-php8.3` image.
  A failed pull of that image reports DRL007 UNKNOWN naming the image
  instead of aborting the drill; CI asserts DRL007 PASS on the healthy
  dummy set and DRL007 FAIL on a broken installation, on MySQL and
  MariaDB.
- ZIP64 archives are read: ZIP64 extra fields and the ZIP64
  end-of-central-directory record are parsed within the existing
  entry-count and size limits. Damaged, multi-disk, or over-limit ZIP64
  still reports ARC013 FAIL.

## 0.2.0

- Rule engine with 103 catalogued rules (SET, ARC, SEC, SQL, FILE, ENV, DRL),
  each with severity, evidence, and remedy; `rules` and `explain` commands.
- Streaming SQL dump analysis, file-versus-database checks, and restore
  environment fit against a configured target.
- Drill findings per DRL rule, MySQL and MariaDB drill matrix in CI.
- `list`, `inspect`, `compare`, `report`, and `doctor` commands; text, JSON,
  HTML, and JUnit reports; profiles, `--only`/`--skip`, `--fail-on`,
  `--password-file`, `--max-size`, `--output`, `--quiet`, and JSON config.

## 0.1.0

- `verify` command for UpdraftPlus backup sets: components, split parts, archive damage, CRC, entry safety, database dump completeness, core tables, wp-config presence.
- `drill` command: restore into throwaway Docker containers on an internal network, import the database, check the site answers, delete everything.
- PASS, FAIL, and UNKNOWN status with reasons, a not-checked list, text and JSON reports, and exit codes 0, 1, 2, and 3.
- Other backup formats are recognized and reported UNKNOWN.
