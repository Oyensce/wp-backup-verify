# Usage

## verify

```bash
php wp-backup-verify.phar verify ./backups
php wp-backup-verify.phar verify ./backups --format=json
php wp-backup-verify.phar verify ./backups --profile=deep --config=config.json
```

The folder holds UpdraftPlus sets. When several are present, the newest by
file-name date is checked; split parts such as `-uploads2.zip` belong in the
same folder, and a gap in the numbering fails SET006.

Findings are ordered worst first, each with its rule ID, severity, evidence,
and fix. The not-checked list names everything the run could not decide.

## drill

```bash
php wp-backup-verify.phar drill ./backups
WP_BACKUP_VERIFY_DB_IMAGE=mariadb:11.4 php wp-backup-verify.phar drill ./backups
```

Needs Docker. The set is verified first; a FAIL set is not drilled. The
extracted copy, containers, and network are deleted afterwards, and cleanup
is itself a rule (DRL018). The drill site has no internet, and mail, cron,
and external requests are disabled. DRL007 runs WP-CLI from the pinned
`wordpress:cli-3.0.1-php8.3` image, pulled before the internal network is
created; if that image cannot be pulled, DRL007 reports UNKNOWN naming the
image and the rest of the drill still runs.

## Other commands

`list`, `inspect`, `compare`, `report`, `doctor`, `rules`, and
`explain <ID>` are covered in the README command list.

## Exit codes

0 PASS, 1 FAIL, 2 bad input or option, 3 UNKNOWN. UNKNOWN means unproven:
unknown format, encrypted parts, or Docker missing for drill. Treat UNKNOWN
as not verified in scripts.
