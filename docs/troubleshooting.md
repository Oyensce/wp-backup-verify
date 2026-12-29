# Troubleshooting

**UNKNOWN, another backup format.** UpdraftPlus sets and All-in-One WP Migration `.wpress` archives are verified. `.daf` files are recognized and reported as UNKNOWN, not guessed at.

**FAIL, missing component files.** Download every part of the set, including split parts such as `-uploads2.zip`, into one folder. Do not rename files.

**FAIL, dump ends in the middle of a statement.** The database backup was cut off. Make a new backup and verify it before relying on it.

**UNKNOWN, database is encrypted.** Encrypted UpdraftPlus databases cannot be verified without the key. Keep the key with the backup, separately.

**UNKNOWN, Docker is not available.** `verify` works without Docker. `drill` needs a working Docker install.

**FAIL, ZIP64 archive is damaged or beyond the supported limit (ARC013).** ZIP64 archives are read like other archives. This failure means the ZIP64 fields are missing or truncated, the archive spans multiple disks, or it exceeds the entry-count or size limits. Make a fresh backup, splitting it into smaller parts in UpdraftPlus if it is very large.
