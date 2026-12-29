<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Verify;

/** Reads a "Header: value" line from the first bytes of a WordPress file. */
final class WordPressHeader
{
    public static function value(string $content, string $header): string
    {
        return preg_match('/' . preg_quote($header, '/') . ':\\s*(.+)/', substr($content, 0, 8192), $m) === 1
            ? trim($m[1]) : '';
    }
}
