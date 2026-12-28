<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Sql;

/**
 * Validates PHP serialized data by parsing it, never by unserializing:
 * backup content is untrusted and object payloads must not be built.
 */
final class SerializedCheck
{
    /** True when the value looks serialized at all. */
    public static function looksSerialized(string $value): bool
    {
        return preg_match('/^(a|O|s|i|d|b|N)[:;]/', trim($value)) === 1;
    }

    public static function isValid(string $value): bool
    {
        $value = trim($value);
        $position = 0;
        if (!self::parseValue($value, $position)) {
            return false;
        }

        return $position === strlen($value);
    }

    private static function parseValue(string $value, int &$position): bool
    {
        $length = strlen($value);
        if ($position >= $length) {
            return false;
        }
        $type = $value[$position];
        if ($type === 'N') {
            $position += 2;

            return ($value[$position - 1] ?? '') === ';';
        }
        if ($position + 1 >= $length || $value[$position + 1] !== ':') {
            return false;
        }
        $position += 2;
        switch ($type) {
            case 'b':
                $ok = in_array($value[$position] ?? '', ['0', '1'], true) && ($value[$position + 1] ?? '') === ';';
                $position += 2;

                return $ok;
            case 'i':
            case 'd':
                $end = strpos($value, ';', $position);
                if ($end === false) {
                    return false;
                }
                $number = substr($value, $position, $end - $position);
                $position = $end + 1;

                return preg_match('/^-?\d+(\.\d+)?([eE][+-]?\d+)?$/', $number) === 1 || $number === 'INF' || $number === 'NAN';
            case 's':
                return self::parseString($value, $position);
            case 'a':
                $count = self::parseCount($value, $position);
                if ($count === null || substr($value, $position, 2) !== ':{') {
                    return false;
                }
                $position += 2;
                for ($i = 0; $i < $count; $i++) {
                    $keyOk = self::parseValue($value, $position);
                    $valueOk = $keyOk && self::parseValue($value, $position);
                    if (!$valueOk) {
                        return false;
                    }
                }
                if (($value[$position] ?? '') !== '}') {
                    return false;
                }
                $position++;

                return true;
            case 'O':
                // Object payloads in options are a red flag, not valid data here.
                return false;
            default:
                return false;
        }
    }

    private static function parseString(string $value, int &$position): bool
    {
        $count = self::parseCount($value, $position);
        if ($count === null || substr($value, $position, 2) !== ':"') {
            return false;
        }
        $position += 2;
        if ($position + $count + 2 > strlen($value)) {
            return false;
        }
        $position += $count;
        if (substr($value, $position, 2) !== '";') {
            return false;
        }
        $position += 2;

        return true;
    }

    private static function parseCount(string $value, int &$position): ?int
    {
        $end = strpos($value, ':', $position);
        if ($end === false) {
            return null;
        }
        $digits = substr($value, $position, $end - $position);
        if (!ctype_digit($digits)) {
            return null;
        }
        $position = $end;

        return (int) $digits;
    }
}
