<?php
// insert_task_request.php
// MIDNIGHT-AWARE INSERTION REQUEST
// Schema unchanged.
//
// Rules:
// - task_insertion_requests.date = WORK DATE / SHIFT DATE
// - task_logs.date = CALENDAR DATE OF START
// - task_logs.end_date = CALENDAR DATE OF END
// - All chronological comparisons use DATE + TIME, never TIME alone.
// - A blank request end_time means: use the next chronological task start.
// - An inserted task inside an overnight task is allowed.
// - affected_log_id points to the CURRENT containing task segment.

require '../connection_db.php';
session_start();
header('Content-Type: application/json');
date_default_timezone_set('Asia/Manila');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'User not authenticated.']);
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$request_uid = 'REQ-' . strtoupper(bin2hex(random_bytes(6)));

$date                  = $_POST['date'] ?? null;
$work_mode_id          = $_POST['work_mode_id'] ?? null;
$task_description_id   = $_POST['task_description_id'] ?? null;
$start_time_input      = trim($_POST['start_time'] ?? '');
$end_time_input        = trim($_POST['end_time'] ?? '');
$reason                = trim($_POST['reason'] ?? '');

if (!$date || !$work_mode_id || !$task_description_id || !$start_time_input || !$reason) {
    echo json_encode(['success' => false, 'message' => 'Please complete all required fields.']);
    exit;
}

function normalizeTime(?string $t): ?string
{
    if ($t === null) return null;
    $t = trim($t);
    if ($t === '' || $t === '--') return null;
    if (preg_match('/^\d{2}:\d{2}$/', $t)) return $t . ':00';
    if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $t)) return substr($t, 0, 5) . ':00';
    return null;
}

function addDays(string $date, int $days): string
{
    return date('Y-m-d', strtotime($date . ' ' . ($days >= 0 ? '+' : '') . $days . ' day'));
}

function makeDT(string $date, string $time): DateTime
{
    return new DateTime($date . ' ' . $time, new DateTimeZone('Asia/Manila'));
}

function diffMinutes(DateTime $a, DateTime $b): int
{
    return max(0, intdiv($b->getTimestamp() - $a->getTimestamp(), 60));
}

function durationString(DateTime $a, DateTime $b): string
{
    $mins = diffMinutes($a, $b);
    return sprintf('%02d:%02d:00', intdiv($mins, 60), $mins % 60);
}

$start_time = normalizeTime($start_time_input);
$end_time   = normalizeTime($end_time_input);

if (!$start_time) {
    echo json_encode(['success' => false, 'message' => 'Invalid start time.']);
    exit;
}

if ($end_time_input !== '' && !$end_time) {
    echo json_encode(['success' => false, 'message' => 'Invalid end time.']);
    exit;
}

// Fetch description.
$taskStmt = $conn->prepare('SELECT description FROM task_descriptions WHERE id = ? LIMIT 1');
$taskStmt->bind_param('i', $task_description_id);
$taskStmt->execute();
$taskRow = $taskStmt->get_result()->fetch_assoc();
$taskStmt->close();

$task_text = strtolower(trim($taskRow['description'] ?? ''));
$isEndShift = ((int)$task_description_id === 11) || strpos($task_text, 'end shift') !== false;

if ($isEndShift) {
    // End Shift does not use a request end time.
    $end_time = null;
}

// Load the shift's existing logs.  We intentionally use task_logs here because
// the approval process also operates on task_logs.
$logsStmt = $conn->prepare('
    SELECT *
    FROM task_logs
    WHERE user_id = ? AND work_date = ?
    ORDER BY id ASC
');
$logsStmt->bind_param('is', $user_id, $date);
$logsStmt->execute();
$logs = $logsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$logsStmt->close();

// Determine call_time from the shift.
$call_time = null;
foreach ($logs as $log) {
    if (!empty($log['call_time'])) {
        $call_time = normalizeTime($log['call_time']);
        break;
    }
}
$call_time = $call_time ?: '00:00:00';

// Convert a task row into a real chronological segment.
$segments = [];
foreach ($logs as $log) {
    $st = normalizeTime($log['start_time'] ?? null);
    if (!$st) continue;

    $sd = !empty($log['date']) ? $log['date'] : $date;
    $startDT = makeDT($sd, $st);

    $et = normalizeTime($log['end_time'] ?? null);
    if (!$et) {
        $segments[] = [
            'log' => $log,
            'open' => true,
            'startDT' => $startDT,
            'endDT' => null
        ];
        continue;
    }

    $ed = !empty($log['end_date']) ? $log['end_date'] : $sd;
    if ($ed === $sd && $et < $st) {
        $ed = addDays($sd, 1);
    }

    $endDT = makeDT($ed, $et);
    if ($endDT <= $startDT) continue;

    $segments[] = [
        'log' => $log,
        'open' => false,
        'startDT' => $startDT,
        'endDT' => $endDT
    ];
}

usort($segments, function ($a, $b) {
    $cmp = $a['startDT']->getTimestamp() <=> $b['startDT']->getTimestamp();
    if ($cmp !== 0) return $cmp;
    return ((int)$a['log']['id']) <=> ((int)$b['log']['id']);
});

// =========================================================
// RESOLVE REQUEST START DATE ADAPTIVELY
// =========================================================
//
// IMPORTANT:
//
// Do NOT decide the calendar date using call_time alone.
//
// The same shift can contain:
//     Sep 21 14:37
//     Sep 21 15:00
//     ...
//     Sep 22 00:35
//
// Therefore the submitted TIME must be tested against
// both possible calendar dates:
//
//     work_date
//     work_date + 1 day
//
// We choose the date that places the request correctly
// in the current chronological shift timeline.
// =========================================================

$startCandidates = [];

$startCandidates[] = makeDT(
    $date,
    $start_time
);

$startCandidates[] = makeDT(
    addDays($date, 1),
    $start_time
);


// ---------------------------------------------------------
// Determine which candidate belongs to this shift.
// ---------------------------------------------------------

$bestCandidate = null;
$bestScore = PHP_INT_MAX;

foreach ($startCandidates as $candidate) {

    /*
     * Score 0:
     * Candidate is inside an existing task.
     *
     * This is the strongest possible match.
     */
    foreach ($segments as $seg) {

        if ($seg['open']) {

            if ($candidate >= $seg['startDT']) {

                $score = 0;

                if ($score < $bestScore) {
                    $bestCandidate = clone $candidate;
                    $bestScore = $score;
                }
            }

            continue;
        }

        if (
            $candidate >= $seg['startDT'] &&
            $candidate < $seg['endDT']
        ) {

            $score = 0;

            if ($score < $bestScore) {
                $bestCandidate = clone $candidate;
                $bestScore = $score;
            }
        }
    }


    /*
     * Score 1:
     * Candidate is in a chronological gap between tasks.
     */
    if ($bestScore > 0) {

        $previous = null;
        $next = null;

        foreach ($segments as $seg) {

            if (
                !$seg['open'] &&
                $seg['endDT'] <= $candidate
            ) {

                if (
                    $previous === null ||
                    $seg['endDT'] > $previous['endDT']
                ) {
                    $previous = $seg;
                }
            }

            if (
                $seg['startDT'] > $candidate
            ) {

                if (
                    $next === null ||
                    $seg['startDT'] < $next['startDT']
                ) {
                    $next = $seg;
                }
            }
        }

        /*
         * A candidate is a valid gap position if:
         *
         * previous task ends before/equal to it
         * AND
         * next task starts after it.
         */
        if (
            $previous !== null &&
            $next !== null &&
            $previous['endDT'] <= $candidate &&
            $candidate < $next['startDT']
        ) {

            $score = 1;

            if ($score < $bestScore) {
                $bestCandidate = clone $candidate;
                $bestScore = $score;
            }
        }
    }
}


// ---------------------------------------------------------
// If there are no existing tasks/gaps that determine the
// date, fall back to the shift call-time rule.
// ---------------------------------------------------------

if ($bestCandidate === null) {

    $fallbackDate =
        ($start_time < $call_time)
        ? addDays($date, 1)
        : $date;

    $bestCandidate = makeDT(
        $fallbackDate,
        $start_time
    );
}


$reqStartDT = $bestCandidate;
$start_date_req = $reqStartDT->format('Y-m-d');

// Find the current task segment containing the requested start.
$affected_log_id = null;
$container = null;

foreach ($segments as $seg) {
    if ($seg['open']) {
        if ($reqStartDT >= $seg['startDT']) {
            $affected_log_id = (int)$seg['log']['id'];
            $container = $seg;
        }
        continue;
    }

    if ($reqStartDT >= $seg['startDT'] && $reqStartDT < $seg['endDT']) {
        $affected_log_id = (int)$seg['log']['id'];
        $container = $seg;
        break;
    }
}

// =========================================================
// FIND NEXT CHRONOLOGICAL TAG / END SHIFT
// =========================================================
//
// For a NULL-end request:
//
// 1. Prefer the next real task.
// 2. If there is no later task, use End Shift as the
//    chronological boundary of the shift.
//
// End Shift has zero duration, so it is not included in
// $segments. We therefore detect it separately.
// =========================================================

$nextTask = null;
$endShiftBoundary = null;


// ---------------------------------------------------------
// 1. Find next real task
// ---------------------------------------------------------

foreach ($segments as $seg) {

    if ($seg['startDT'] > $reqStartDT) {

        $nextTask = $seg;

        break;
    }
}


// ---------------------------------------------------------
// 2. Find End Shift separately
// ---------------------------------------------------------

foreach ($logs as $log) {

    $logTaskDescriptionId = (int)($log['task_description_id'] ?? 0);

    $logDescription = '';

    if ($logTaskDescriptionId > 0) {

        $descCheck = $conn->prepare("
            SELECT description
            FROM task_descriptions
            WHERE id = ?
            LIMIT 1
        ");

        $descCheck->bind_param(
            "i",
            $logTaskDescriptionId
        );

        $descCheck->execute();

        $descCheckRow =
            $descCheck->get_result()->fetch_assoc();

        $descCheck->close();

        $logDescription =
            strtolower(
                trim(
                    $descCheckRow['description'] ?? ''
                )
            );
    }


    $logIsEndShift =
        ($logTaskDescriptionId === 11) ||
        strpos($logDescription, 'end shift') !== false;


    if (!$logIsEndShift) {
        continue;
    }


    $endShiftTime =
        normalizeTime(
            $log['start_time'] ?? null
        );

    if (!$endShiftTime) {
        continue;
    }


    $endShiftDate =
        !empty($log['date'])
        ? $log['date']
        : $date;


    $candidateEndShift =
        makeDT(
            $endShiftDate,
            $endShiftTime
        );


    /*
     * If the stored End Shift date is somehow still
     * the work date but its time is earlier than the
     * shift's first chronological task, allow the
     * next calendar day.
     */
    if (
        $candidateEndShift <= $reqStartDT &&
        $endShiftTime < $start_time
    ) {

        $candidateEndShift =
            makeDT(
                addDays($endShiftDate, 1),
                $endShiftTime
            );
    }


    /*
     * End Shift must be AFTER the requested start.
     */
    if ($candidateEndShift <= $reqStartDT) {
        continue;
    }


    /*
     * Keep the earliest valid End Shift boundary.
     */
    if (
        $endShiftBoundary === null ||
        $candidateEndShift < $endShiftBoundary
    ) {

        $endShiftBoundary =
            $candidateEndShift;
    }
}

// End Shift is always a point event.  Its calendar date follows the shift timeline.
if ($isEndShift) {
    // If there is a previous task with an end, End Shift belongs at that end.
    if ($nextTask && $nextTask['startDT'] > $reqStartDT) {
        // Keep the user-selected start if it is valid; otherwise normal validation below applies.
    }

    // For an End Shift entered at a post-midnight time, use the next-day date.
    $start_date_req = ($start_time < $call_time) ? addDays($date, 1) : $date;
    $reqStartDT = makeDT($start_date_req, $start_time);

    // Close an open task at End Shift, if one exists.
    foreach ($segments as $seg) {
        if ($seg['open'] && $reqStartDT >= $seg['startDT']) {
            $affected_log_id = (int)$seg['log']['id'];
            break;
        }
    }

    $end_date = $start_date_req;
} else {
    // Explicit end: build its calendar date using the request/container context.
    if ($end_time !== null) {
        if ($container && !$container['open'] && $end_time < $start_time) {
            // Explicit rollover inside an overnight container.
            $end_date = addDays($reqStartDT->format('Y-m-d'), 1);
        } elseif ($container && !$container['open'] && $end_time >= $start_time) {
            $end_date = $reqStartDT->format('Y-m-d');
        } else {
            $end_date = ($end_time < $start_time)
                ? addDays($reqStartDT->format('Y-m-d'), 1)
                : $reqStartDT->format('Y-m-d');
        }

        $reqEndDT = makeDT($end_date, $end_time);

        // An explicit end must not pass beyond the containing closed task.
        if ($container && !$container['open'] && $reqEndDT > $container['endDT']) {
            echo json_encode([
                'success' => false,
                'message' => 'End time exceeds the task/shift boundary. The inserted task must remain within the current shift segment.'
            ]);
            exit;
        }

        if ($reqEndDT <= $reqStartDT) {
            echo json_encode(['success' => false, 'message' => 'Start time must be earlier than end time.']);
            exit;
        }
    } else {

        // =====================================================
        // NULL END
        // =====================================================
        //
        // Priority:
        //
        // 1. Next actual task
        // 2. End Shift boundary
        // 3. Remain open only if the current task itself
        //    is genuinely open and there is no boundary.
        // =====================================================

        if ($nextTask) {

            // Normal case:
            // use the next chronological task's start.

            $reqEndDT =
                clone $nextTask['startDT'];

            $end_date =
                $reqEndDT->format('Y-m-d');
        } elseif ($endShiftBoundary) {

            // No later task exists, but End Shift does.
            //
            // Therefore the inserted task consumes the
            // remaining time up to End Shift.

            $reqEndDT =
                clone $endShiftBoundary;

            $end_date =
                $reqEndDT->format('Y-m-d');
        } elseif ($container && $container['open']) {

            // No next task and no End Shift boundary.
            // Keep the inserted task open.

            $reqEndDT = null;
            $end_date = null;
        } else {

            echo json_encode([
                'success' => false,
                'message' =>
                'Unable to determine the end time. No later task or End Shift boundary exists.'
            ]);

            exit;
        }
    }
}

// =========================================================
// VALIDATE THAT THE INSERTION BELONGS TO THE SHIFT
// =========================================================
//
// A request is valid when:
//
// 1. It is inside an existing task
//    -> $affected_log_id exists
//
// OR
//
// 2. It is between existing chronological tasks
//    -> $nextTask exists
//
// OR
//
// 3. It starts after the last task but before End Shift
//    -> $endShiftBoundary exists
//
// The third case is important for:
//
//     Sep 21 15:00 -> 16:00
//     Sep 21 16:00 -> Sep 22 00:35   <-- new task
//     Sep 22 00:35 -> 00:35          <-- End Shift
//
// =========================================================

if (
    !$isEndShift &&
    !$affected_log_id &&
    !$nextTask &&
    !$endShiftBoundary
) {

    echo json_encode([
        'success' => false,
        'message' =>
        'The insertion does not fit within the current shift. No later task or End Shift boundary was found.'
    ]);

    exit;
}

// Store TIME values in the request table.  The actual calendar relationship is
// carried by end_date and reconstructed by approval using DateTime.
$start_time_db = $reqStartDT->format('H:i:s');
$end_time_db = $reqEndDT ? $reqEndDT->format('H:i:s') : null;
$end_date_db = $reqEndDT ? $reqEndDT->format('Y-m-d') : null;

$stmt = $conn->prepare('
    INSERT INTO task_insertion_requests
      (request_uid, user_id, date, work_mode_id, task_description_id,
       start_time, end_time, end_date, reason, status, created_at, affected_log_id)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'Pending\', NOW(), ?)
');

$stmt->bind_param(
    'sisiissssi',
    $request_uid,
    $user_id,
    $date,
    $work_mode_id,
    $task_description_id,
    $start_time_db,
    $end_time_db,
    $end_date_db,
    $reason,
    $affected_log_id
);

if ($stmt->execute()) {
    echo json_encode([
        'success' => true,
        'message' => 'Task insertion request submitted successfully.'
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'Failed to submit task insertion request.']);
}

$stmt->close();
$conn->close();
