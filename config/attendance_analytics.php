<?php

function attendance_warning_threshold(): float
{
    $configuredThreshold = getenv('ATTENDANCE_WARNING_THRESHOLD');

    if ($configuredThreshold === false || trim($configuredThreshold) === '') {
        return 75.0;
    }

    if (!is_numeric($configuredThreshold)) {
        throw new RuntimeException('ATTENDANCE_WARNING_THRESHOLD must be a number from 0 to 100.');
    }

    $threshold = (float) $configuredThreshold;
    if (!is_finite($threshold) || $threshold < 0 || $threshold > 100) {
        throw new RuntimeException('ATTENDANCE_WARNING_THRESHOLD must be a number from 0 to 100.');
    }

    return $threshold;
}

function attendance_percentage_from_counts(int $present, int $absent, int $late): ?float
{
    $eligibleRecords = $present + $absent + $late;
    if ($eligibleRecords === 0) {
        return null;
    }

    return round(100 * ($present + $late) / $eligibleRecords, 1);
}

function attendance_consecutive_classes_to_threshold(
    int $present,
    int $absent,
    int $late,
    float $threshold
): ?int {
    if (
        $present < 0
        || $absent < 0
        || $late < 0
        || !is_finite($threshold)
        || $threshold < 0
        || $threshold > 100
    ) {
        throw new InvalidArgumentException('Invalid attendance target inputs.');
    }

    $eligibleRecords = $present + $absent + $late;
    if ($eligibleRecords === 0) {
        return null;
    }

    $attendedRecords = $present + $late;
    if ($attendedRecords * 100 >= $threshold * $eligibleRecords) {
        return 0;
    }
    if ($threshold === 100.0) {
        return null;
    }

    return (int) ceil(
        (($threshold * $eligibleRecords) - (100 * $attendedRecords))
        / (100 - $threshold)
    );
}

function attendance_parse_date(mixed $value, string $format): DateTimeImmutable|false
{
    if (!is_string($value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
    $dateErrors = DateTimeImmutable::getLastErrors();
    if (
        $date === false
        || $date->format($format) !== $value
        || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))
    ) {
        return false;
    }

    return $date;
}
