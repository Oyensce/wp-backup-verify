# Changelog

## 0.1.0

- `verify` command for UpdraftPlus backup sets: components, split parts, archive damage, CRC, entry safety, database dump completeness, core tables, wp-config presence.
- `drill` command: restore into throwaway Docker containers on an internal network, import the database, check the site answers, delete everything.
- PASS, FAIL, and UNKNOWN status with reasons, a not-checked list, text and JSON reports, and exit codes 0, 1, 2, and 3.
- Other backup formats are recognized and reported UNKNOWN.
