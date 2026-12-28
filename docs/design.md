# Design

User: a site owner, freelancer, or small agency holding WordPress backup files they have never tested.

Problem: backups report success while being incomplete or damaged, and the failure is found during a disaster.

Promise: in one command, learn whether the backup set you already have is complete and undamaged, and optionally prove it restores.

Must-have features, at most five:

1. `verify` an UpdraftPlus set by reading it: components, split parts, archive damage, CRC, dump completeness, core tables.
2. Honest PASS, FAIL, or UNKNOWN with reasons and a not-checked list.
3. `drill` restore into throwaway Docker containers with no internet, then delete everything.
4. Text and JSON reports with exit codes for scripts and CI.
5. Safety against hostile archives: traversal, symlinks, zip bombs, giant archives, secret leakage into reports.

Deliberately not done: making backups, restoring over a live site, other formats until UpdraftPlus is mature, malware scanning, cloud storage access, scheduling, alerts, AI.

Success measure: a new user gets a useful verdict within two minutes with one command, and a damaged backup is never reported PASS.

Threat model: the backup is secret and untrusted. It may contain credentials, personal data, malware, and crafted archives. Originals are read only. Nothing is uploaded. Backup PHP runs only inside the drill container, which has an internal network, no sensitive mounts, mail and cron disabled, and is removed afterwards. Reports carry names and counts, never row data or secrets.
