<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Sql;

/**
 * Streaming SQL dump analysis. Statements are tokenized with string and
 * comment awareness; only structure is kept (table names, counts, and a
 * few named options), never row data, hashes, or personal data.
 */
final class DumpAnalyzer
{
    public const CORE_SUFFIXES = [
        'options', 'users', 'usermeta', 'posts', 'postmeta', 'comments',
        'commentmeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'links',
    ];
    private const STATEMENT_CAP = 4194304;
    private const WANTED_OPTIONS = ['siteurl', 'home', 'active_plugins', 'template', 'stylesheet', 'db_version'];

    private string $buffer = '';
    private int $bytes = 0;
    private int $maxStatementBytes = 0;
    private int $invalidUtf8Chunks = 0;
    private bool $endMarker = false;
    private string $tail = '';

    /** @var array<string, array{charset: string, collation: string, engine: string, autoIncrement: ?int, columns: list<string>}> */
    private array $tables = [];

    /** @var array<string, int> */
    private array $createCounts = [];

    /** @var array<string, int> */
    private array $insertRows = [];

    /** @var array<string, string> */
    private array $options = [];

    private bool $hasAdministrator = false;
    private int $serializedChecked = 0;
    private int $serializedBroken = 0;

    /** @var list<string> */
    private array $definers = [];

    /** @var list<string> */
    private array $foreignKeys = [];

    /** @var list<string> */
    private array $viewsTriggers = [];

    /** @var list<string> */
    private array $dangerous = [];

    /** @var array<string, int> largest explicit first-column id per table */
    private array $maxExplicitId = [];

    private string $dumpHeader = '';

    /** @var list<string> attachment paths relative to uploads */
    private array $attachmentPaths = [];

    public function feed(string $chunk): void
    {
        $this->bytes += strlen($chunk);
        if (preg_match('//u', $chunk) !== 1) {
            $this->invalidUtf8Chunks++;
        }
        if (strlen($this->dumpHeader) < 4096) {
            $this->dumpHeader .= substr($chunk, 0, 4096 - strlen($this->dumpHeader));
        }
        $this->tail = substr($this->tail . $chunk, -8192);
        $text = $this->buffer . $chunk;
        $this->buffer = '';
        $length = strlen($text);
        $start = 0;
        $state = 'normal';
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            $next = $text[$i + 1] ?? '';
            switch ($state) {
                case 'single':
                    if ($char === '\\') {
                        $i++;
                    } elseif ($char === "'" && $next === "'") {
                        $i++;
                    } elseif ($char === "'") {
                        $state = 'normal';
                    }
                    break;
                case 'double':
                    if ($char === '\\') {
                        $i++;
                    } elseif ($char === '"') {
                        $state = 'normal';
                    }
                    break;
                case 'backtick':
                    if ($char === '`') {
                        $state = 'normal';
                    }
                    break;
                case 'lineComment':
                    if ($char === "\n") {
                        $state = 'normal';
                    }
                    break;
                case 'blockComment':
                    if ($char === '*' && $next === '/') {
                        $state = 'normal';
                        $i++;
                    }
                    break;
                default:
                    if ($char === "'") {
                        $state = 'single';
                    } elseif ($char === '"') {
                        $state = 'double';
                    } elseif ($char === '`') {
                        $state = 'backtick';
                    } elseif ($char === '-' && $next === '-' && ($text[$i + 2] ?? ' ') === ' ') {
                        $state = 'lineComment';
                    } elseif ($char === '#') {
                        $state = 'lineComment';
                    } elseif ($char === '/' && $next === '*') {
                        $state = 'blockComment';
                        $i++;
                    } elseif ($char === ';') {
                        $statement = substr($text, $start, $i - $start);
                        $this->maxStatementBytes = max($this->maxStatementBytes, strlen($statement));
                        $this->recordStatement($statement);
                        $start = $i + 1;
                    }
            }
        }
        $rest = substr($text, $start);
        // Cap the unfinished statement so one huge INSERT stays bounded;
        // the head names the table, the tail proves truncation.
        $this->buffer = strlen($rest) > self::STATEMENT_CAP
            ? substr($rest, 0, 65536) . substr($rest, -4096)
            : $rest;
        $this->unclosedState = $state === 'normal' || $state === 'lineComment' ? '' : $state;
    }

    private string $unclosedState = '';

    /** @return array<string, mixed> */
    public function finish(): array
    {
        $this->endMarker = preg_match('/(-- Dump completed|mysqldump.*completed|Dump completed)/i', $this->tail) === 1;
        $meaningfulTail = trim((string) preg_replace(
            '/(--[^\n]*|#[^\n]*|\/\*![^*]*\*\/|\/\*[^*]*\*\/)/',
            '',
            $this->buffer,
        ));
        $truncated = $meaningfulTail !== '';
        $tables = array_keys($this->tables);
        sort($tables);
        $prefixes = [];
        $missingCore = [];
        foreach (self::CORE_SUFFIXES as $suffix) {
            $found = false;
            foreach ($tables as $table) {
                if ($table === $suffix || str_ends_with($table, '_' . $suffix)) {
                    $found = true;
                    $prefixes[substr($table, 0, strlen($table) - strlen($suffix))] = true;
                }
            }
            if (!$found) {
                $missingCore[] = $suffix;
            }
        }
        $insertWithoutCreate = [];
        foreach (array_keys($this->insertRows) as $table) {
            if (!isset($this->tables[$table])) {
                $insertWithoutCreate[] = $table;
            }
        }
        $duplicateCreates = array_keys(array_filter($this->createCounts, static fn(int $count): bool => $count > 1));
        $charsets = [];
        $collations = [];
        $engines = [];
        foreach ($this->tables as $info) {
            if ($info['charset'] !== '') {
                $charsets[$info['charset']] = true;
            }
            if ($info['collation'] !== '') {
                $collations[$info['collation']] = true;
            }
            if ($info['engine'] !== '') {
                $engines[$info['engine']] = true;
            }
        }
        $autoIncrementCollisions = [];
        foreach ($this->tables as $table => $info) {
            if ($info['autoIncrement'] !== null
                && ($this->maxExplicitId[$table] ?? 0) >= $info['autoIncrement']) {
                $autoIncrementCollisions[] = $table;
            }
        }
        $multisiteSigns = false;
        foreach ($tables as $table) {
            if (preg_match('/_\d+_(posts|options)$/', $table) === 1
                || str_ends_with($table, '_blogs') || str_ends_with($table, '_sitemeta')) {
                $multisiteSigns = true;
            }
        }
        $multisiteMissing = [];
        if ($multisiteSigns) {
            foreach (['blogs', 'site', 'sitemeta', 'blogmeta'] as $suffix) {
                $found = false;
                foreach ($tables as $table) {
                    if (str_ends_with($table, '_' . $suffix)) {
                        $found = true;
                    }
                }
                if (!$found) {
                    $multisiteMissing[] = $suffix;
                }
            }
        }
        $usersTable = self::tableWithSuffix($tables, 'users');
        $serverVersion = '';
        if (preg_match('/(?:MySQL|MariaDB)[^\n]*?(\d+\.\d+\.\d+)/i', $this->dumpHeader, $m) === 1) {
            $serverVersion = $m[1];
        }

        return [
            'bytes' => $this->bytes, 'tables' => $tables, 'tableInfo' => $this->tables,
            'insertRows' => $this->insertRows, 'options' => $this->options,
            'truncated' => $truncated, 'unclosed' => $this->unclosedState,
            'endMarker' => $this->endMarker, 'missingCore' => $missingCore,
            'prefixes' => array_keys($prefixes), 'insertWithoutCreate' => $insertWithoutCreate,
            'duplicateCreates' => $duplicateCreates, 'charsets' => array_keys($charsets),
            'collations' => array_keys($collations), 'engines' => array_keys($engines),
            'invalidUtf8Chunks' => $this->invalidUtf8Chunks,
            'maxStatementBytes' => $this->maxStatementBytes,
            'hasAdministrator' => $this->hasAdministrator,
            'usersRows' => $usersTable === null ? 0 : ($this->insertRows[$usersTable] ?? 0),
            'serializedChecked' => $this->serializedChecked,
            'serializedBroken' => $this->serializedBroken,
            'definers' => $this->definers, 'foreignKeys' => $this->foreignKeys,
            'viewsTriggers' => $this->viewsTriggers, 'dangerous' => $this->dangerous,
            'autoIncrementCollisions' => $autoIncrementCollisions,
            'multisite' => $multisiteSigns, 'multisiteMissing' => $multisiteMissing,
            'serverVersion' => $serverVersion,
            'attachmentPaths' => $this->attachmentPaths,
        ];
    }

    /** @param list<string> $tables */
    private static function tableWithSuffix(array $tables, string $suffix): ?string
    {
        foreach ($tables as $table) {
            if ($table === $suffix || str_ends_with($table, '_' . $suffix)) {
                return $table;
            }
        }

        return null;
    }

    private function recordStatement(string $statement): void
    {
        $head = self::stripLeadingComments($statement);
        if ($head === '') {
            return;
        }
        if (preg_match('/DEFINER\s*=\s*`?[^`\s]+`?@`?[^`\s]+`?/i', $head) === 1) {
            $this->definers[] = 'a statement carries a DEFINER clause';
        }
        if (preg_match('/^(DROP DATABASE|GRANT |CREATE USER|LOAD DATA|SHUTDOWN|ALTER USER)/i', $head) === 1
            || preg_match('/INTO (OUTFILE|DUMPFILE)/i', $head) === 1) {
            $this->dangerous[] = strtoupper(strtok($head, " \t\n") ?: 'statement');
        }
        if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`?([A-Za-z0-9_]+)`?/i', $head, $m) === 1) {
            $table = $m[1];
            $this->createCounts[$table] = ($this->createCounts[$table] ?? 0) + 1;
            $this->tables[$table] = [
                'charset' => self::matchOne('/(?:DEFAULT )?CHARSET[= ]([A-Za-z0-9_]+)/i', $head),
                'collation' => self::matchOne('/COLLATE[= ]([A-Za-z0-9_]+)/i', $head),
                'engine' => self::matchOne('/ENGINE[= ]([A-Za-z0-9_]+)/i', $head),
                'autoIncrement' => preg_match('/AUTO_INCREMENT=(\d+)/i', $head, $ai) === 1 ? (int) $ai[1] : null,
                'columns' => self::createColumns($head),
            ];
            if (preg_match_all('/REFERENCES `?([A-Za-z0-9_]+)`?/i', $head, $refs) > 0) {
                foreach ($refs[1] as $referenced) {
                    $this->foreignKeys[] = $referenced;
                }
            }

            return;
        }
        if (preg_match('/^CREATE (?:OR REPLACE )?(VIEW|TRIGGER|PROCEDURE|FUNCTION|EVENT)\b/i', $head, $m) === 1) {
            $this->viewsTriggers[] = strtolower($m[1]);

            return;
        }
        if (preg_match('/^INSERT INTO `?([A-Za-z0-9_]+)`?\s*(\([^)]*\))?\s*VALUES\s*(.+)$/is', $head, $m) === 1) {
            $table = $m[1];
            $columns = $m[2] !== ''
                ? array_map(static fn(string $c): string => trim($c, " `\t\n"), explode(',', trim($m[2], '()')))
                : ($this->tables[$table]['columns'] ?? []);
            $rows = self::parseTuples($m[3]);
            $this->insertRows[$table] = ($this->insertRows[$table] ?? 0) + count($rows);
            foreach ($rows as $row) {
                $first = $row[0] ?? null;
                if (is_int($first)) {
                    $this->maxExplicitId[$table] = max($this->maxExplicitId[$table] ?? 0, $first);
                }
                $this->recordRow($table, $columns, $row);
            }
        }
    }

    /**
     * @param list<string> $columns
     * @param list<string|int|null> $row
     */
    private function recordRow(string $table, array $columns, array $row): void
    {
        $byColumn = [];
        foreach ($columns as $index => $column) {
            $byColumn[strtolower($column)] = $row[$index] ?? null;
        }
        if (str_ends_with($table, '_options') || $table === 'options') {
            $name = $byColumn['option_name'] ?? null;
            $value = $byColumn['option_value'] ?? null;
            if (is_string($name) && is_string($value)) {
                if (in_array($name, self::WANTED_OPTIONS, true)) {
                    $this->options[$name] = $value;
                }
                if (SerializedCheck::looksSerialized($value)) {
                    $this->serializedChecked++;
                    if (!SerializedCheck::isValid($value)) {
                        $this->serializedBroken++;
                    }
                }
            }
        }
        if (str_ends_with($table, '_postmeta') || $table === 'postmeta') {
            $key = $byColumn['meta_key'] ?? null;
            $value = $byColumn['meta_value'] ?? null;
            if ($key === '_wp_attached_file' && is_string($value) && $value !== '') {
                $this->attachmentPaths[] = $value;
            }
        }
        if (str_ends_with($table, '_usermeta') || $table === 'usermeta') {
            $key = $byColumn['meta_key'] ?? null;
            $value = $byColumn['meta_value'] ?? null;
            if (is_string($key) && str_ends_with($key, 'capabilities') && is_string($value)
                && str_contains($value, 'administrator')) {
                $this->hasAdministrator = true;
            }
        }
    }

    /** @return list<string> */
    private static function createColumns(string $statement): array
    {
        $open = strpos($statement, '(');
        if ($open === false) {
            return [];
        }
        $depth = 0;
        $end = null;
        $length = strlen($statement);
        for ($i = $open; $i < $length; $i++) {
            if ($statement[$i] === '(') {
                $depth++;
            } elseif ($statement[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        if ($end === null) {
            return [];
        }
        $columns = [];
        foreach (self::splitTopLevel(substr($statement, $open + 1, $end - $open - 1)) as $definition) {
            $definition = trim($definition);
            if (preg_match('/^`([A-Za-z0-9_]+)`/', $definition, $m) === 1
                || preg_match('/^([A-Za-z0-9_]+)\s/', $definition, $m) === 1) {
                $word = strtoupper($m[1]);
                if (!in_array($word, ['PRIMARY', 'KEY', 'UNIQUE', 'INDEX', 'CONSTRAINT', 'FOREIGN', 'FULLTEXT', 'CHECK'], true)) {
                    $columns[] = $m[1];
                }
            }
        }

        return $columns;
    }

    /** @return list<string> */
    private static function splitTopLevel(string $text): array
    {
        $parts = [];
        $depth = 0;
        $start = 0;
        $inSingle = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($inSingle) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($char === "'") {
                $inSingle = true;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = substr($text, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($text, $start);

        return $parts;
    }

    /** @return list<list<string|int|null>> */
    private static function parseTuples(string $values): array
    {
        $rows = [];
        $length = strlen($values);
        $i = 0;
        while ($i < $length && count($rows) < 100000) {
            if ($values[$i] !== '(') {
                $i++;
                continue;
            }
            $i++;
            $row = [];
            while ($i < $length) {
                while ($i < $length && str_contains(" \t\r\n", $values[$i])) {
                    $i++;
                }
                if (($values[$i] ?? '') === "'") {
                    [$string, $i] = self::parseSqlString($values, $i);
                    $row[] = $string;
                } elseif (preg_match('/\G-?\d+/', $values, $m, 0, $i) === 1) {
                    $row[] = (int) $m[0];
                    $i += strlen($m[0]);
                } elseif (preg_match('/\GNULL/i', $values, $m, 0, $i) === 1) {
                    $row[] = null;
                    $i += 4;
                } else {
                    // Unsupported literal: skip to the next separator.
                    while ($i < $length && !str_contains(',)', $values[$i])) {
                        $i++;
                    }
                    $row[] = null;
                }
                while ($i < $length && str_contains(" \t\r\n", $values[$i])) {
                    $i++;
                }
                if (($values[$i] ?? '') === ',') {
                    $i++;
                    continue;
                }
                if (($values[$i] ?? '') === ')') {
                    $i++;
                }
                break;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array{0: string, 1: int} */
    private static function parseSqlString(string $text, int $start): array
    {
        $out = '';
        $length = strlen($text);
        $i = $start + 1;
        while ($i < $length) {
            $char = $text[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $out .= match ($text[$i + 1]) {
                    'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0",
                    default => $text[$i + 1],
                };
                $i += 2;
            } elseif ($char === "'" && ($text[$i + 1] ?? '') === "'") {
                $out .= "'";
                $i += 2;
            } elseif ($char === "'") {
                return [$out, $i + 1];
            } else {
                $out .= $char;
                $i++;
            }
        }

        return [$out, $i];
    }

    private static function stripLeadingComments(string $statement): string
    {
        $head = ltrim($statement);
        while (str_starts_with($head, '--') || str_starts_with($head, '#') || str_starts_with($head, '/*')) {
            if (str_starts_with($head, '/*')) {
                $end = strpos($head, '*/');
                if ($end === false) {
                    return '';
                }
                $head = ltrim(substr($head, $end + 2));
                continue;
            }
            $newline = strpos($head, "\n");
            if ($newline === false) {
                return '';
            }
            $head = ltrim(substr($head, $newline + 1));
        }

        return $head;
    }

    private static function matchOne(string $pattern, string $text): string
    {
        return preg_match($pattern, $text, $m) === 1 ? strtolower($m[1]) : '';
    }
}
