# Architecture

Core logic is separate from the command line interface.

- `src/Cli` parses arguments and maps status to exit codes.
- `src/Format` recognizes backup sets by file name. UpdraftPlus is the only verified format; foreign files are named so the report can say UNKNOWN with a reason.
- `src/Archive` is a streaming ZIP reader with hard limits, plus entry safety checks. It exists because ext-zip is missing on some plain PHP installs and because untrusted archives need entry-count, size, ratio, and CRC control while inflating. Nothing is extracted during verify.
- `src/Verify` runs the read-only checks and inspects the SQL dump as a stream, keeping table names and counts only.
- `src/Drill` restores into Docker containers through an argument-list process runner, never a shell string. The command plan is a pure function so tests can assert the network and mount rules without Docker.
- `src/Report` renders text and JSON from the same report object.

Runtime dependencies: PHP 8.3 or newer, ext-json, ext-zlib. Nothing else.
