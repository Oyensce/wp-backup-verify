# Research notes

Checked again before building, December 2026. The gap is narrower than the first market scan suggested, so claims stay narrow.

## Existing free tools

- Rehearsa (https://wordpress.org/plugins/rehearsa/) is a free WordPress plugin that checks UpdraftPlus backups on the server and test-boots them in the browser with WordPress Playground. It needs a WordPress install or a browser session, and loads the Playground runtime from wordpress.org for the test-boot.
- BackupEase (https://wordpress.org/plugins/backupease/) can test backups, mainly its own, inside WordPress.
- RestoreLatch (https://restorelatch.com/guides/restorelatch-vs-updraftplus-for-verifying-scheduled-wordpress-backups/) watches remote storage for fresh, complete-looking parts; it does not open archives. Paid beyond one monitor.
- BlogVault test-restore is paid and only covers backups it made itself.

Not found: a free standalone CLI that verifies an existing UpdraftPlus set offline, scriptably, and drill-restores it into a real MySQL and PHP container. That is the gap this tool fills. This is a search result, not a claim of being first.

## Formats

- UpdraftPlus: files share a prefix, ending in `-db.gz`, `-plugins.zip`, `-themes.zip`, `-uploads.zip`, `-others.zip`, optionally `-mu-plugins.zip` and split parts such as `-uploads2.zip`. Encrypted databases end in `.gz.crypt`. Sources: https://restorelatch.com/guides/restorelatch-vs-updraftplus-for-verifying-scheduled-wordpress-backups/ and https://docs.downdrill.com/restores/
- All-in-One WP Migration: one proprietary `.wpress` archive, opened by its own plugin. Source: https://duplicator.com/backup-file-extension-list/
- Duplicator: an archive (`.zip` or proprietary `.daf`) plus a matching `installer.php`. Source: https://duplicator.com/backup-file-extension-list/

Decision: UpdraftPlus first until mature. Other formats are recognized and reported UNKNOWN.
