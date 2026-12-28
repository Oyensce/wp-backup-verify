# JSON report schema

`--format=json` prints one object:

| Field | Type | Meaning |
|---|---|---|
| `tool` | string | Always `wp-backup-verify` |
| `level` | string | `verify` or `drill` |
| `format` | string | Backup format, or `unknown` |
| `subject` | string | Backup set prefix or folder name |
| `status` | string | `PASS`, `FAIL`, or `UNKNOWN` |
| `duration_seconds` | number | Wall time of the run |
| `checks` | array | Findings, worst first |
| `not_checked` | array of string | What was not checked, and why |

Each check: `id` (rule ID, may be empty for format-level notes), `name`,
`severity` (`critical`, `warning`, `info`), `status`, `evidence` (also
mirrored as `detail`), and `remedy`. Evidence never contains row data,
password hashes, or secrets.

Exit codes mirror the status: 0 PASS, 1 FAIL, 2 bad input, 3 UNKNOWN.
