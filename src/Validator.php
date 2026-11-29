<?php
declare(strict_types=1);

/**
 * Server-side validation. Browser validation is only a convenience; every
 * rule is re-checked here. Each method returns [cleanData, errorsByField].
 */
final class Validator
{
    public const SEVERITIES = ['partial', 'full'];
    public const STATUS_ORDER = ['reported' => 0, 'verified' => 1, 'crew' => 2, 'restored' => 3];
    private const MAX_AGE_DAYS = 7;
    private const CLOCK_SKEW_SECONDS = 120;

    /**
     * Parse an ISO-8601 timestamp (as produced by Date.toISOString()) and return
     * it normalised to UTC: 2026-11-29T16:30:00Z. Returns null if invalid.
     */
    public static function parseUtc(mixed $value): ?string
    {
        if (!is_string($value)
            || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/', $value)) {
            return null;
        }
        try {
            $dt = new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    private static function text(mixed $v, int $min, int $max, string $label, array &$errors, string $field, bool $required = true): string
    {
        if ($v === null || $v === '') {
            if ($required) {
                $errors[$field] = "$label is required.";
            }
            return '';
        }
        if (!is_string($v)) {
            $errors[$field] = "$label must be text.";
            return '';
        }
        $v = trim($v);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) {
            $errors[$field] = "$label contains invalid characters.";
            return '';
        }
        $len = mb_strlen($v, 'UTF-8');
        if ($len < $min || $len > $max) {
            $errors[$field] = $min > 0
                ? "$label must be $min-$max characters."
                : "$label must be at most $max characters.";
        }
        return $v;
    }

    /**
     * Fields a reporter can supply when editing their own report.
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    public static function reportEditable(array $in, array $serviceKeys): array
    {
        $e = [];
        $clean = [];
        $clean['reporter_name'] = self::text($in['reporter_name'] ?? null, 2, 60, 'Name', $e, 'reporter_name');
        $clean['email'] = self::text($in['email'] ?? null, 0, 80, 'Email', $e, 'email', false);
        if ($clean['email'] !== '' && !isset($e['email']) && !filter_var($clean['email'], FILTER_VALIDATE_EMAIL)) {
            $e['email'] = 'Enter a valid email address or leave it empty.';
        }
        $sev = $in['severity'] ?? null;
        if (!is_string($sev) || !in_array($sev, self::SEVERITIES, true)) {
            $e['severity'] = 'Choose partial or full.';
        }
        $clean['severity'] = is_string($sev) ? $sev : '';
        $clean['description'] = self::text($in['description'] ?? null, 10, 280, 'Description', $e, 'description');

        $services = $in['services'] ?? [];
        if (!is_array($services) || !array_is_list($services) || count($services) > count($serviceKeys)) {
            $e['services'] = 'Services must be a list.';
            $services = [];
        } else {
            foreach ($services as $s) {
                if (!is_string($s) || !in_array($s, $serviceKeys, true)) {
                    $e['services'] = 'Unknown service selected.';
                    break;
                }
            }
        }
        $clean['services'] = array_values(array_unique(array_filter($services, 'is_string')));
        return [$clean, $e];
    }

    /**
     * Full validation for a new report.
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    public static function reportNew(array $in, array $zoneCodes, array $serviceKeys): array
    {
        [$clean, $e] = self::reportEditable($in, $serviceKeys);

        $zone = $in['zone'] ?? null;
        if (!is_string($zone) || !in_array($zone, $zoneCodes, true)) {
            $e['zone'] = 'Choose a zone from the list.';
        }
        $clean['zone'] = is_string($zone) ? $zone : '';

        $started = self::parseUtc($in['started_at'] ?? null);
        if ($started === null) {
            $e['started_at'] = 'Enter a valid start time.';
        } else {
            $ts = strtotime($started);
            if ($ts > time() + self::CLOCK_SKEW_SECONDS) {
                $e['started_at'] = 'Start time cannot be in the future.';
            } elseif ($ts < time() - self::MAX_AGE_DAYS * 86400) {
                $e['started_at'] = 'Start time is more than ' . self::MAX_AGE_DAYS . ' days ago.';
            }
        }
        $clean['started_at'] = $started ?? '';
        $clean['allow_duplicate'] = ($in['allow_duplicate'] ?? false) === true;
        return [$clean, $e];
    }

    /**
     * Desk update: optional status move (forward only), required note, optional ETR.
     * @param array<string,mixed> $outage current row
     * @return array{0: array<string,mixed>, 1: array<string,string>}
     */
    public static function deskUpdate(array $in, array $outage): array
    {
        $e = [];
        $clean = [];

        $status = $in['status'] ?? $outage['status'];
        if (!is_string($status) || !isset(self::STATUS_ORDER[$status])) {
            $e['status'] = 'Unknown status.';
            $status = $outage['status'];
        } elseif (self::STATUS_ORDER[$status] < self::STATUS_ORDER[$outage['status']]) {
            $e['status'] = 'Status can only move forward.';
        }
        $clean['status'] = $status;

        $clean['note'] = self::text($in['note'] ?? null, 1, 200, 'Update note', $e, 'note');

        $etr = $in['etr_at'] ?? null;
        $clean['etr_at'] = null;
        if ($etr !== null && $etr !== '') {
            $parsed = self::parseUtc($etr);
            if ($parsed === null) {
                $e['etr_at'] = 'Recovery estimate is not a valid date.';
            } elseif (strtotime($parsed) <= strtotime($outage['started_at'])) {
                $e['etr_at'] = 'Recovery estimate must be after the outage start time.';
            } elseif ($status === 'restored') {
                $e['etr_at'] = 'Remove the estimate when marking as restored.';
            } else {
                $clean['etr_at'] = $parsed;
            }
        }
        $clean['etr_note'] = self::text($in['etr_note'] ?? null, 0, 120, 'Estimate note', $e, 'etr_note', false);
        return [$clean, $e];
    }

    /** Filters for list queries (all optional; unknown values are rejected, not trusted). */
    public static function listFilters(array $q, array $zoneCodes, array $serviceKeys): array
    {
        $e = [];
        $f = ['zone' => '', 'status' => '', 'service' => '', 'q' => '', 'sort' => 'newest'];
        foreach (['zone', 'status', 'service', 'q', 'sort'] as $k) {
            if (isset($q[$k]) && !is_string($q[$k])) {
                $e[$k] = 'Invalid filter.';
            } elseif (isset($q[$k])) {
                $f[$k] = trim($q[$k]);
            }
        }
        if ($f['zone'] !== '' && !in_array($f['zone'], $zoneCodes, true)) {
            $e['zone'] = 'Unknown zone.';
        }
        if ($f['status'] !== '' && $f['status'] !== 'active' && !isset(self::STATUS_ORDER[$f['status']])) {
            $e['status'] = 'Unknown status.';
        }
        if ($f['service'] !== '' && !in_array($f['service'], $serviceKeys, true)) {
            $e['service'] = 'Unknown service.';
        }
        if (!in_array($f['sort'], ['newest', 'longest', 'confirmed'], true)) {
            $e['sort'] = 'Unknown sort order.';
        }
        if (mb_strlen($f['q'], 'UTF-8') > 60) {
            $e['q'] = 'Search text is too long.';
        }
        return [$f, $e];
    }
}
