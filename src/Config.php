<?php
declare(strict_types=1);

/**
 * Reads settings from real environment variables, falling back to an
 * optional .env file in the project root (never committed - see .gitignore).
 */
final class Config
{
    private static bool $loaded = false;

    public static function root(): string
    {
        return dirname(__DIR__);
    }

    public static function get(string $key, string $default = ''): string
    {
        self::load();
        $value = getenv($key);
        return ($value === false || $value === '') ? $default : $value;
    }

    public static function dbPath(): string
    {
        $path = self::get('DB_PATH', self::root() . '/data/outages.sqlite');
        return $path;
    }

    /** Confirmations needed to auto-verify a report (instructor rule knob). */
    public static function verifyThreshold(): int
    {
        return max(1, (int) self::get('VERIFY_THRESHOLD', '3'));
    }

    /** Same-zone active reports within this many hours count as duplicates. */
    public static function duplicateWindowHours(): int
    {
        return max(1, (int) self::get('DUPLICATE_WINDOW_HOURS', '6'));
    }

    private static function load(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;
        $file = self::root() . '/.env';
        if (!is_file($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            if ($k !== '' && getenv($k) === false) {
                putenv($k . '=' . trim($v, " \t\"'"));
            }
        }
    }
}
