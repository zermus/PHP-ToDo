<?php

declare(strict_types=1);

namespace App\Installer;

use RuntimeException;

final class SetupAttempts
{
    /** Check and record a key attempt atomically without a database connection. */
    public static function check(string $key, string $submitted): int
    {
        $dir = APP_ROOT . '/var';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create setup state directory.');
        }
        $mask = umask(0077);
        try {
            $file = fopen($dir . '/setup_attempts.json', 'c+');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new RuntimeException('Cannot open setup rate-limit state.');
        }
        try {
            if (!flock($file, LOCK_EX)) {
                throw new RuntimeException('Cannot lock setup rate-limit state.');
            }
            $raw = stream_get_contents($file);
            $attempts = $raw === '' ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $ip = 'ip:' . request_client_ip();
            $now = time();
            foreach ($attempts as $bucket => $timestamps) {
                $attempts[$bucket] = array_values(array_filter($timestamps, static fn (int $ts): bool => $ts > $now - 900));
                if (!$attempts[$bucket]) {
                    unset($attempts[$bucket]);
                }
            }
            if (count($attempts[$ip] ?? []) >= 5) {
                return 429;
            }
            if ($key !== '' && hash_equals($key, $submitted)) {
                return 200;
            }
            $attempts[$ip][] = $now;
            $json = json_encode($attempts, JSON_THROW_ON_ERROR);
            rewind($file);
            if (!ftruncate($file, 0) || fwrite($file, $json) !== strlen($json) || !fflush($file)) {
                throw new RuntimeException('Cannot save setup rate-limit state.');
            }
            return 403;
        } finally {
            fclose($file);
        }
    }
}
