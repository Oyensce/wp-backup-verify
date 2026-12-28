# Usage

## verify

```bash
php wp-backup-verify.phar verify ./backups
php wp-backup-verify.phar verify ./backups --json
```

The folder holds one UpdraftPlus set. When several sets are present, the newest by file-name date is checked. Split parts such as `-uploads2.zip` belong in the same folder; a gap in the numbering fails.

Checks: required components, split-part gaps, zip structure and truncation, every file inflated with CRC verified, traversal and symlink entries, compression-ratio and size limits, database gzip integrity, dump completeness, core WordPress tables, wp-config presence.

## drill

```bash
php wp-backup-verify.phar drill ./backups
```

Needs Docker. The set is verified first; a FAIL set is not drilled. The extracted copy, containers, and network are deleted afterwards. The drill site is reachable only on 127.0.0.1 during the run, has no internet, and has mail, cron, and external requests disabled.

## Exit codes

0 PASS, 1 FAIL, 2 bad input or option, 3 UNKNOWN. UNKNOWN means unproven: unknown format, encrypted parts, or Docker missing for drill. Treat UNKNOWN as not verified in scripts.
