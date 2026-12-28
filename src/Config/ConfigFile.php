<?php

declare(strict_types=1);

namespace Oyensce\WpBackupVerify\Config;

use RuntimeException;

/**
 * JSON config: profile, only, skip, failOn, maxSizeBytes, maxPacketBytes,
 * and target environment for ENV rules. Unknown keys are rejected so a
 * typo cannot silently disable a check.
 */
final class ConfigFile
{
    private const KEYS = ['profile', 'only', 'skip', 'failOn', 'maxSizeBytes', 'maxPacketBytes', 'target'];

    /** @return array<string, mixed> */
    public static function load(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException('cannot read config file: ' . $path);
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('config file is not a JSON object: ' . $path);
        }
        $config = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key) || !in_array($key, self::KEYS, true)) {
                throw new RuntimeException('unknown config key: ' . (is_string($key) ? $key : gettype($key)));
            }
            $config[$key] = $value;
        }

        return $config;
    }
}
