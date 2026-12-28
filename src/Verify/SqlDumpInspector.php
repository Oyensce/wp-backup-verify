<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

/**
 * Reads a SQL dump as a stream and reports structure only: table names and
 * statement counts. Row data is never kept, so hashes and personal data in
 * the dump cannot reach a report.
 */
final class SqlDumpInspector
{
    private const CORE_TABLE_SUFFIXES = [
        'options', 'users', 'usermeta', 'posts', 'postmeta', 'comments',
        'commentmeta', 'terms', 'term_taxonomy', 'term_relationships', 'links',
    ];

    private string $buffer = '';
    private bool $inSingleQuote = false;
    private bool $escaped = false;
    private string $lastStatementTail = '';

    /** @var array<string, true> */
    private array $createdTables = [];

    /** @var array<string, int> */
    private array $insertCounts = [];

    private int $bytesSeen = 0;

    public function feed(string $chunk): void
    {
        $this->bytesSeen += strlen($chunk);
        $text = $this->buffer . $chunk;
        $this->buffer = '';
        $length = strlen($text);
        $statementStart = 0;
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($this->inSingleQuote) {
                if ($this->escaped) {
                    $this->escaped = false;
                } elseif ($char === '\\') {
                    $this->escaped = true;
                } elseif ($char === "'") {
                    // A doubled quote is an escaped quote in MySQL dumps.
                    if ($i + 1 < $length && $text[$i + 1] === "'") {
                        $i++;
                    } else {
                        $this->inSingleQuote = false;
                    }
                }
                continue;
            }
            if ($char === "'") {
                $this->inSingleQuote = true;
            } elseif ($char === ';') {
                $this->recordStatement(substr($text, $statementStart, $i - $statementStart));
                $statementStart = $i + 1;
            }
        }
        // Keep only the unfinished tail; cap it so one huge INSERT cannot
        // grow memory without bound. The head is enough to name the table.
        $tail = substr($text, $statementStart);
        $this->lastStatementTail = $tail;
        $this->buffer = strlen($tail) > 1048576 ? substr($tail, 0, 4096) . substr($tail, -1024) : $tail;
    }

    /**
     * @return array{bytes: int, tables: list<string>, inserts: array<string, int>,
     *               missingCoreTables: list<string>, truncated: bool, detail: string}
     */
    public function finish(): array
    {
        $tail = trim($this->lastStatementTail);
        // Trailing comments and conditional-comment trailers are fine.
        $meaningfulTail = trim((string) preg_replace('/(--[^\n]*|#[^\n]*|\/\*![^*]*\*\/|\/\*[^*]*\*\/)/', '', $tail));
        $truncated = $this->inSingleQuote || $meaningfulTail !== '';
        $tables = array_keys($this->createdTables);
        sort($tables);
        $missing = [];
        foreach (self::CORE_TABLE_SUFFIXES as $suffix) {
            $found = false;
            foreach ($tables as $table) {
                if ($table === $suffix || str_ends_with($table, '_' . $suffix)) {
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $missing[] = $suffix;
            }
        }

        return [
            'bytes' => $this->bytesSeen,
            'tables' => $tables,
            'inserts' => $this->insertCounts,
            'missingCoreTables' => $missing,
            'truncated' => $truncated,
            'detail' => $truncated
                ? 'dump ends in the middle of a statement; the database part is incomplete'
                : 'dump ends cleanly after a complete statement',
        ];
    }

    private function recordStatement(string $statement): void
    {
        $head = ltrim($statement);
        // Skip leading comment lines so the keyword is at the front.
        while (str_starts_with($head, '--') || str_starts_with($head, '#') || str_starts_with($head, '/*')) {
            $newline = strpos($head, "\n");
            if ($newline === false) {
                return;
            }
            $head = ltrim(substr($head, $newline + 1));
        }
        if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`?([A-Za-z0-9_]+)`?/i', $head, $m) === 1) {
            $this->createdTables[$m[1]] = true;
        } elseif (preg_match('/^INSERT INTO `?([A-Za-z0-9_]+)`?/i', $head, $m) === 1) {
            $this->insertCounts[$m[1]] = ($this->insertCounts[$m[1]] ?? 0) + 1;
        }
    }
}
