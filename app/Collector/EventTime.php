<?php

namespace App\Collector;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

final class EventTime
{
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})?$/D', $value)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('Europe/Lisbon'));
        } catch (Exception) {
            return null;
        }
        if (DateTimeImmutable::getLastErrors() || $date->format('Y-m-d\TH:i:s') !== substr($value, 0, 19)) {
            return null;
        }

        return CarbonImmutable::instance($date)->utc();
    }
}
