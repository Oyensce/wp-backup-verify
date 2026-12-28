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

Limits: ZIP64 still reports ARC013 FAIL. Encrypted entries report UNKNOWN.
Tar sets are recognized and checked for truncation and links, but not verified
as backup sets. Hardlinks cannot exist in zip; SEC004 applies to tar input.

Not tested locally: a real UpdraftPlus set from a live site (dummy fixtures
only, by design), archives near the size limits, and drill (unchanged in M1).
