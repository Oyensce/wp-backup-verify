# Rule catalog

Every rule has a fixed ID, a severity, evidence, and a remedy. A rule is
marked implemented only when a dummy fixture proves it fires. Rules that are
not implemented yet are listed so the gap stays visible; they never pass silently.
Run `explain <ID>` for the full text of one rule.

## SET

| ID | Severity | Implemented | Rule |
|---|---|---|---|
| SET001 | critical | yes | Database component present |
| SET002 | warning | yes | Plugins component present |
| SET003 | warning | yes | Themes component present |
| SET004 | warning | yes | Uploads component present |
| SET005 | warning | yes | Others component present |
| SET006 | critical | yes | Split archive parts complete |
| SET007 | info | yes | Files from more than one backup run share the folder |
| SET008 | critical | yes | No empty backup files |
| SET009 | info | yes | An unrecognized file sits in the backup folder |
| SET010 | critical | yes | No duplicate component files |
| SET011 | critical | yes | Backup log reports an error |
| SET012 | critical | yes | Backup log stops before completion |
## ARC

| ID | Severity | Implemented | Rule |
|---|---|---|---|
| ARC001 | critical | yes | Archive headers intact |
| ARC002 | critical | yes | Archive not truncated |
| ARC003 | critical | yes | Zip central directory present |
| ARC004 | critical | yes | Entry CRC matches |
| ARC005 | critical | yes | Gzip trailer matches |
| ARC006 | critical | yes | Tar archive not truncated |
| ARC007 | critical | yes | Entry size matches its header |
| ARC008 | warning | yes | Duplicate entries inside one archive |
| ARC009 | critical | yes | Compression method is not supported |
| ARC010 | critical | yes | Archive is encrypted and no password was given |
| ARC011 | critical | yes | Archive password is wrong |
| ARC012 | warning | yes | Entry name encoding is damaged |
| ARC013 | critical | yes | ZIP64 archive is damaged or beyond the supported limit |
| ARC014 | critical | yes | File extension does not match its content |
| ARC015 | critical | yes | Archive cannot be read from disk |
## SEC

| ID | Severity | Implemented | Rule |
|---|---|---|---|
| SEC001 | critical | yes | Entry path escapes the restore folder |
| SEC002 | critical | yes | Entry path is absolute |
| SEC003 | critical | yes | Symlink entry points outside the backup |
| SEC004 | critical | yes | Hardlink entry |
| SEC005 | critical | yes | Archive expands past the total size limit |
| SEC006 | critical | yes | Extreme compression ratio |
| SEC007 | critical | yes | Too many entries in one archive |
| SEC008 | critical | yes | Entry nesting is excessive |
| SEC009 | critical | yes | Entry name contains control characters |
| SEC010 | critical | yes | Entry names collide when case is ignored |
## SQL

| ID | Severity | Implemented | Rule |
|---|---|---|---|
| SQL001 | critical | yes | Database dump not empty |
| SQL002 | critical | yes | Dump ends in the middle of a statement |
| SQL003 | critical | yes | String or comment is not closed |
| SQL004 | warning | yes | End-of-dump marker is missing |
| SQL005 | critical | yes | Core WordPress tables present |
| SQL006 | critical | yes | Table prefixes are mixed |
| SQL007 | critical | yes | Insert targets a table that is never created |
| SQL008 | critical | yes | Table is created more than once |
| SQL009 | critical | yes | Users table has no rows |
| SQL010 | critical | yes | No administrator account exists |
| SQL011 | critical | yes | Site URL options are missing |
| SQL012 | critical | yes | Active plugins option is damaged |
| SQL013 | critical | yes | Serialized data is damaged |
| SQL014 | warning | yes | Character sets are inconsistent |
| SQL015 | critical | yes | Collation needs a newer database |
| SQL016 | warning | yes | Dump contains invalid UTF-8 |
| SQL017 | critical | yes | Statement exceeds the packet limit |
| SQL018 | critical | yes | Storage engine is not supported |
| SQL019 | critical | yes | Definer needs special privileges |
| SQL020 | critical | yes | Foreign key points at a missing table |
| SQL021 | critical | yes | Auto-increment values collide |
| SQL022 | critical | yes | View or trigger is problematic |
| SQL023 | critical | yes | Multisite tables are incomplete |
| SQL024 | critical | yes | Database version does not match the core |
| SQL025 | critical | yes | Statement outside normal dump patterns |
## FILE

| ID | Severity | Implemented | Rule |
|---|---|---|---|
| FILE001 | warning | yes | Active plugins present in the archive |
| FILE002 | warning | yes | Active theme present in the archive |
| FILE003 | warning | yes | Parent theme is missing |
| FILE004 | warning | yes | Plugin header is damaged |
| FILE005 | warning | yes | Theme stylesheet is missing |
| FILE006 | warning | yes | Must-use plugin or drop-in is missing |
| FILE007 | warning | yes | Attachment has no file in uploads |
| FILE008 | warning | yes | Image size variant is missing |
| FILE009 | warning | yes | Upload file is empty |
| FILE010 | warning | yes | PHP file is truncated or does not parse |
| FILE011 | warning | yes | PHP file inside uploads |
| FILE012 | info | yes | Cache or old backup files were backed up |
| FILE013 | warning | yes | Archive nested inside the backup |
| FILE014 | warning | yes | Required folder is empty |
| FILE015 | info | yes | WordPress core or wp-config in the backup |
## ENV

| ID | Severity | Implemented | Rule |
|---|---|---|---|
| ENV001 | warning | yes | PHP version fit |
| ENV002 | warning | yes | WordPress version fit |
| ENV003 | warning | yes | MySQL or MariaDB version fit |
| ENV004 | warning | yes | PHP extension fit |
| ENV005 | warning | yes | Multisite fit |
| ENV006 | warning | yes | Disk space needed |
| ENV007 | warning | yes | Memory needed |
| ENV008 | warning | yes | Site URL difference |
## DRL

| ID | Severity | Implemented | Rule |
|---|---|---|---|
| DRL001 | critical | yes | Matching WordPress core is installed |
| DRL002 | critical | yes | Temporary wp-config is created |
| DRL003 | critical | yes | Database container becomes ready |
| DRL004 | critical | yes | Database imports without error |
| DRL005 | critical | yes | Table and row counts match the dump |
| DRL006 | critical | yes | Files extract cleanly |
| DRL007 | critical | yes | WP-CLI can read the installation |
| DRL008 | critical | yes | Database upgrade does not fail |
| DRL009 | critical | yes | Homepage answers 200 |
| DRL010 | critical | yes | Login page renders |
| DRL011 | critical | yes | REST API responds |
| DRL012 | critical | yes | Sample pages and media answer |
| DRL013 | critical | yes | No PHP fatal errors |
| DRL014 | critical | yes | No white screen |
| DRL015 | critical | yes | Active plugins load |
| DRL016 | critical | yes | Active theme renders |
| DRL017 | critical | yes | Containers have no outgoing access |
| DRL018 | critical | yes | All drill resources are cleaned up |
