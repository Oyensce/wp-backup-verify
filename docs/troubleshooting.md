# Troubleshooting

**UNKNOWN, another backup format.** Only UpdraftPlus sets are verified in this version. `.wpress` and `.daf` files are recognized and reported, not guessed at.

**FAIL, missing component files.** Download every part of the set, including split parts such as `-uploads2.zip`, into one folder. Do not rename files.

**FAIL, dump ends in the middle of a statement.** The database backup was cut off. Make a new backup and verify it before relying on it.

**UNKNOWN, database is encrypted.** Encrypted UpdraftPlus databases cannot be verified without the key. Keep the key with the backup, separately.

**UNKNOWN, Docker is not available.** `verify` works without Docker. `drill` needs a working Docker install.

**FAIL, ZIP64 archives are not supported yet.** Split the backup into smaller parts in UpdraftPlus, or verify the components another way until ZIP64 support lands.
