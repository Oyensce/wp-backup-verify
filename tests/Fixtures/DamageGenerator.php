<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Tests\Fixtures;

use RuntimeException;
use ZipArchive;

/**
 * Breaks a healthy dummy set in one specific way per method, so each rule
 * has a fixture that must trigger it. Dummy data only.
 */
final class DamageGenerator
{
    public static function healthy(string $folder): string
    {
        foreach (glob($folder . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        return FixtureBuilder::healthySet($folder);
    }

    public static function removeComponent(string $folder, string $component): void
    {
        $suffix = $component === 'db' ? '-db.gz' : '-' . $component . '.zip';
        unlink($folder . '/' . FixtureBuilder::PREFIX . $suffix);
    }

    public static function emptyFile(string $folder): void
    {
        file_put_contents($folder . '/' . FixtureBuilder::PREFIX . '-themes.zip', '');
    }

    public static function unknownFile(string $folder): void
    {
        file_put_contents($folder . '/notes.txt', "dummy\n");
    }

    public static function duplicatePart(string $folder): void
    {
        copy(
            $folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip',
            $folder . '/' . FixtureBuilder::PREFIX . '-uploads1.zip',
        );
    }

    public static function secondSet(string $folder): void
    {
        foreach (glob($folder . '/' . FixtureBuilder::PREFIX . '-*') ?: [] as $file) {
            $name = str_replace('2026-01-01-1200', '2025-12-01-1200', basename($file));
            $name = str_replace('abc123def456', 'fff000fff000', $name);
            copy($file, $folder . '/' . $name);
        }
    }

    public static function logWithError(string $folder): void
    {
        file_put_contents($folder . '/backup.log', "starting\nERROR: upload failed\n");
    }

    public static function logComplete(string $folder): void
    {
        file_put_contents($folder . '/backup.log', "starting\nbackup complete\n");
    }

    public static function gzipTrailer(string $folder): void
    {
        $file = $folder . '/' . FixtureBuilder::PREFIX . '-db.gz';
        $bytes = (string) file_get_contents($file);
        $bytes[strlen($bytes) - 5] = chr(ord($bytes[strlen($bytes) - 5]) ^ 0xFF);
        file_put_contents($file, $bytes);
    }

    public static function extensionMismatch(string $folder): void
    {
        file_put_contents($folder . '/' . FixtureBuilder::PREFIX . '-plugins.zip', "plain text, not a zip\n");
    }

    public static function duplicateEntry(string $folder): void
    {
        // ZipArchive refuses duplicate names, so build the zip by hand.
        $local = '';
        $central = '';
        foreach (["one\n", "two\n"] as $content) {
            $name = 'photo.txt';
            $crc = crc32($content);
            $offset = strlen($local);
            $local .= "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, 0, 0, 0, $crc, strlen($content), strlen($content), strlen($name), 0)
                . $name . $content;
            $central .= "PK\x01\x02" . pack('vvvvvvVVVvvvvvVV', 20, 20, 0, 0, 0, 0, $crc, strlen($content), strlen($content), strlen($name), 0, 0, 0, 0, 0, $offset)
                . $name;
        }
        $zip = $local . $central . "PK\x05\x06" . pack('vvvvVVv', 0, 0, 2, 2, strlen($central), strlen($local), 0);
        file_put_contents($folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip', $zip);
    }

    public static function caseCollision(string $folder): void
    {
        self::zip($folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip', [
            ['Photo.txt', "one\n"], ['photo.txt', "two\n"],
        ]);
    }

    public static function absolutePath(string $folder): void
    {
        self::zip($folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip', [
            ['/etc/passwd', "dummy\n"],
        ]);
    }

    public static function controlName(string $folder): void
    {
        self::zip($folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip', [
            ["bad\x01name.txt", "dummy\n"],
        ]);
    }

    public static function deepNesting(string $folder): void
    {
        $name = implode('/', array_fill(0, 40, 'a')) . '/file.txt';
        self::zip($folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip', [[$name, "dummy\n"]]);
    }

    public static function invalidUtf8Name(string $folder): void
    {
        self::zip($folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip', [
            ["bad\xFFname.txt", "dummy\n"],
        ]);
    }

    public static function crcDamage(string $folder): void
    {
        $file = $folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip';
        self::zip($file, [['photo.txt', str_repeat('dummy photo data ', 200)]]);
        $bytes = (string) file_get_contents($file);
        // Flip a byte inside the compressed data, after the local header.
        $offset = 30 + strlen('photo.txt') + 10;
        $bytes[$offset] = chr(ord($bytes[$offset]) ^ 0xFF);
        file_put_contents($file, $bytes);
    }

    public static function unsupportedMethod(string $folder): void
    {
        $file = $folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip';
        self::zip($file, [['photo.txt', "dummy\n"]]);
        $bytes = (string) file_get_contents($file);
        // Method field: local header offset 8, central directory offset +10.
        $bytes[8] = chr(99);
        $central = strpos($bytes, "PK\x01\x02");
        if ($central !== false) {
            $bytes[$central + 10] = chr(99);
        }
        file_put_contents($file, $bytes);
    }

    public static function zip64Marker(string $folder): void
    {
        $file = $folder . '/' . FixtureBuilder::PREFIX . '-uploads.zip';
        self::zip($file, [['photo.txt', "dummy\n"]]);
        $bytes = (string) file_get_contents($file);
        $central = strpos($bytes, "PK\x01\x02");
        if ($central !== false) {
            // Uncompressed size field becomes the ZIP64 sentinel.
            $bytes = substr_replace($bytes, "\xFF\xFF\xFF\xFF", $central + 24, 4);
        }
        file_put_contents($file, $bytes);
    }

    public static function tarWithHardlink(string $folder): void
    {
        file_put_contents($folder . '/dummy.tar', self::tarEntry('file.txt', '1', '/etc/passwd')
            . str_repeat("\0", 1024));
    }

    public static function truncatedTar(string $folder): void
    {
        file_put_contents($folder . '/dummy.tar', substr(self::tarEntry('file.txt', '0', ''), 0, 200));
    }

    /** Replace the dump with a mutated copy of the healthy one. */
    public static function mutateSql(string $folder, callable $mutate): void
    {
        $sql = FixtureBuilder::sqlDump();
        $mutated = $mutate($sql);
        file_put_contents(
            $folder . '/' . FixtureBuilder::PREFIX . '-db.gz',
            gzencode(is_string($mutated) ? $mutated : $sql),
        );
    }

    private static function tarEntry(string $name, string $type, string $link): string
    {
        $header = str_pad($name, 100, "\0")
            . str_pad('0000644', 8, "\0") . str_pad('0000000', 8, "\0") . str_pad('0000000', 8, "\0")
            . str_pad('00000000000', 12, "\0") . str_pad('00000000000', 12, "\0")
            . str_repeat(' ', 8) . $type . str_pad($link, 100, "\0")
            . "ustar\0" . '00' . str_repeat("\0", 247);
        $checksum = 0;
        for ($i = 0; $i < 512; $i++) {
            $checksum += ord($header[$i]);
        }
        $header = substr_replace($header, str_pad(decoct($checksum), 6, '0', STR_PAD_LEFT) . "\0 ", 148, 8);

        return $header;
    }

    /** @param list<array{0: string, 1: string}> $entries */
    private static function zip(string $file, array $entries): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('cannot build fixture zip');
        }
        foreach ($entries as [$name, $content]) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
    }
}
