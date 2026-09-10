<?php

/**
 * Shared helpers for DTR amendment date/time handling (midnight-aware).
 */

function amendment_normalize_time(?string $t): ?string
{
    if ($t === null) return null;
    $t = trim($t);
    if ($t === '' || $t === '--') return null;

    if (preg_match('/^\d{2}:\d{2}$/', $t)) return $t . ':00';
    if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $t)) return $t;

    return null;
}

/**
 * Resolve the calendar `date` column when amending start_time.
 *
 * Priority:
 * 1. Explicit new_date from the form
 * 2. Midnight crossing: new start earlier than old start => next calendar day
 * 3. Row end_date when it already spans past base date (End Shift / overnight rows)
 * 4. Fall back to the log's current date
 */
function amendment_resolve_calendar_date(
    string $baseDate,
    ?string $oldStart,
    ?string $newStart,
    ?string $explicitDate = null,
    ?string $rowEndDate = null
): string {
    if (!empty($explicitDate)) {
        return $explicitDate;
    }

    if ($baseDate === '') {
        return $explicitDate ?? '';
    }

    $oldNorm = amendment_normalize_time($oldStart);
    $newNorm = amendment_normalize_time($newStart);

    if ($oldNorm && $newNorm && $newNorm < $oldNorm) {
        $dt = new DateTime($baseDate);
        $dt->modify('+1 day');
        return $dt->format('Y-m-d');
    }

    if (
        !empty($rowEndDate)
        && $rowEndDate > $baseDate
        && $newNorm
        && $oldNorm
        && $newNorm <= $oldNorm
    ) {
        return $rowEndDate;
    }

    return $baseDate;
}

/**
 * Build the stored new_value payload: "YYYY-MM-DD HH:MM:SS"
 */
function amendment_build_start_time_value(
    string $calendarDate,
    string $startTime
): string {
    $normalized = amendment_normalize_time($startTime) ?? trim($startTime);
    return trim($calendarDate) . ' ' . $normalized;
}

/** 
 * Build the new amendment payload.
 *
 * Format:
 * YYYY-MM-DD|HH:MM:SS|HH:MM:SS
 */
function amendment_build_task_value(
    string $calendarDate,
    string $startTime,
    ?string $endTime = null
): string {

    $start = amendment_normalize_time($startTime) ?? '';
    $end   = amendment_normalize_time($endTime ?? $startTime) ?? $start;

    return implode('|', [
        trim($calendarDate),
        $start,
        $end
    ]);
}
