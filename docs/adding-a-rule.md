# Adding a rule

Every rule detects a real failure, has a fixture, and has a test. No filler.

1. Take the next ID in its domain (SET, ARC, SEC, SQL, FILE, ENV, DRL) and
   add it to `src/Rule/Catalog.php` with severity, remedy, and explanation.
   Mark it implemented only when the test below passes.
2. Evaluate it where its evidence lives. Emit PASS only when the check
   actually ran; missing data means UNKNOWN or a not-checked entry.
3. Add a damage method to `tests/Fixtures/DamageGenerator.php` (or a SQL
   mutation) and a test proving the healthy set passes and the damaged set
   fires exactly this rule.
4. Regenerate the table in `docs/rules.md` and note the rule in
   `docs/milestones.md`.
