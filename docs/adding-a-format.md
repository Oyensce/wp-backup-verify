# Adding a backup format

A format enters only with dummy fixtures and tests. Until then it reports
UNKNOWN, never PASS.

1. Verify the format from official documentation or source. Note what the
   free version does and does not back up; absence of something it never
   backs up is not a failure.
2. Implement `Oyensce\WpBackupVerify\Format\BackupFormat`: file-name
   parsing into prefix, component, and split index, required components,
   and recognition of look-alike files.
3. Build dummy fixtures in `tests/Fixtures` from invented data only:
   a healthy set plus one damaged variant per rule the format can trigger.
4. Wire discovery and the verifier so existing SET, ARC, SEC, SQL, FILE,
   and ENV rules evaluate the new format's components.
5. Update `docs/rules.md`, `docs/milestones.md`, and the README limits.
   State plainly what the format support does not cover yet.
