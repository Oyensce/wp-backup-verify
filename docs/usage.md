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

## Run it on a schedule

Run `verify` after each backup and alert on exit 1 (FAIL) and exit 3
(UNKNOWN). UNKNOWN is not success: the backup is unproven. Write the
report to a file so the alert can point at it. Replace the placeholder
paths with your own, run against the backup folder itself or a copy of
it, and never share backup files or reports outside your own systems:
reports can name tables, paths, and site details.

Cron, daily at 04:30. Cron mails any output, so the script only prints
when the result is not PASS:

```bash
# crontab -e
30 4 * * * /usr/local/bin/wp-backup-verify-check.sh
```

```bash
#!/bin/sh
# /usr/local/bin/wp-backup-verify-check.sh
php /opt/wp-backup-verify/wp-backup-verify.phar verify /srv/backups \
  --format=json --output=/var/log/wp-backup-verify/last.json
code=$?
if [ "$code" -ne 0 ]; then
  echo "wp-backup-verify exit $code (1 FAIL, 2 bad input, 3 UNKNOWN): see /var/log/wp-backup-verify/last.json"
fi
exit "$code"
```

systemd service and timer:

```ini
# /etc/systemd/system/wp-backup-verify.service
[Unit]
Description=Verify the newest WordPress backup set
After=network.target

[Service]
Type=oneshot
ExecStart=/bin/sh -c 'php /opt/wp-backup-verify/wp-backup-verify.phar verify /srv/backups --format=json --output=/var/log/wp-backup-verify/last.json; code=$?; if [ $code -ne 0 ]; then echo "wp-backup-verify exit $code (1 FAIL, 2 bad input, 3 UNKNOWN)"; fi; exit $code'
```

```ini
# /etc/systemd/system/wp-backup-verify.timer
[Unit]
Description=Verify WordPress backups daily

[Timer]
OnCalendar=daily
Persistent=true

[Install]
WantedBy=timers.target
```

Enable with `systemctl enable --now wp-backup-verify.timer`. A failed
unit (exit 1 or 3) shows in `systemctl status wp-backup-verify` and can
drive your usual alerting, for example an `OnFailure=` unit. Check the
units before enabling them with `systemd-analyze verify
wp-backup-verify.service wp-backup-verify.timer` where systemd is
available.
