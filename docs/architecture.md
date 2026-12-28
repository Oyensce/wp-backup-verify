# Architecture

```text
src/
  Cli/         commands, options, exit codes
  Discovery/   grouping a folder into backup sets
  Format/      one adapter per backup plugin, behind BackupFormat
  Archive/     streaming zip, gzip, and tar readers with hard limits
  Sql/         streaming dump tokenizer and serialized-data parser
  Rule/        the 103-rule catalog: ID, severity, remedy, explanation
  Engine/      findings and severity
  Verify/      gathering evidence and evaluating rules
  Drill/       throwaway Docker restore and probes
  Report/      text, JSON, HTML, and JUnit reporters
  Config/      JSON config file
```

PHP 8.3+, distributed as a PHAR with a plain stub (no
`Phar::interceptFileFuncs`, so relative paths resolve from the working
folder). The runtime has no third-party packages; development uses PHPUnit,
PHPStan at level max, and PHP-CS-Fixer.

Archives and dumps are processed as streams with bounded memory. Evidence
gathering keeps structure only: names, sizes, counts, and small header
files. Row data, password hashes, and secrets never enter a report.

Status aggregation: a FAIL at or above `--fail-on` severity decides FAIL,
then UNKNOWN, then PASS. Info findings never decide. No deciding findings
means UNKNOWN, never PASS.
