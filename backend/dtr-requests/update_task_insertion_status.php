<?php
// update_task_insertion_status.php
// MIDNIGHT-AWARE INSERTION APPROVAL - SCHEMA UNCHANGED
//
// Important design rule for this test version:
// We DO split task_logs rows when necessary, but we never rebuild/delete the
// entire shift.  Each subsequent insertion works against the current
// chronological segment, so an already-split task is naturally handled.

require '../connection_db.php';
session_start();
header('Content-Type: application/json');
date_default_timezone_set('Asia/Manila');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized access.']);
    exit;
}

$processed_by = (int)$_SESSION['user_id'];
$role = (string)$_SESSION['role'];

function floorToMinute(?string $t): ?string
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

function fmtDurationMinutes(int $mins): string
{
    return sprintf('%02d:%02d:00', intdiv($mins, 60), $mins % 60);
}

// Format elapsed DateTime duration as HH:MM:SS.
function durationString(DateTime $start, DateTime $end): string
{
    return fmtDurationMinutes(diffMinutes($start, $end));
}

function overlaps(DateTime $aStart, DateTime $aEnd, DateTime $bStart, DateTime $bEnd): bool
{
    return ($aStart < $bEnd) && ($bStart < $aEnd);
}

$request_uid = $_POST['request_uid'] ?? null;
$newStatus = $_POST['status'] ?? null;

if (!$request_uid || !$newStatus) {
    echo json_encode(['success' => false, 'message' => 'Missing required parameters.']);
    exit;
}

$newStatusLower = strtolower(trim($newStatus));

// ---------------------------------------------------------
// Load request
// ---------------------------------------------------------
$q = $conn->prepare('SELECT * FROM task_insertion_requests WHERE request_uid = ? LIMIT 1');
$q->bind_param('s', $request_uid);
$q->execute();
$request = $q->get_result()->fetch_assoc();
$q->close();

if (!$request) {
    echo json_encode(['success' => false, 'message' => 'Request not found.']);
    exit;
}

$user_id = (int)$request['user_id'];
$work_date = $request['date'];
$work_mode_id = (int)$request['work_mode_id'];
$task_description_id = (int)$request['task_description_id'];
$start_time_req = floorToMinute($request['start_time'] ?? null);
$end_time_req = floorToMinute($request['end_time'] ?? null);
$req_end_date_raw = $request['end_date'] ?? null;
$reason = (string)($request['reason'] ?? '');
$affected_log_id = !empty($request['affected_log_id']) ? (int)$request['affected_log_id'] : null;

if (!$user_id || !$work_date || !$start_time_req) {
    echo json_encode(['success' => false, 'message' => 'Invalid request fields (user/date/start_time).']);
    exit;
}

// ---------------------------------------------------------
// Task description
// ---------------------------------------------------------
$descStmt = $conn->prepare('SELECT description FROM task_descriptions WHERE id = ? LIMIT 1');
$descStmt->bind_param('i', $task_description_id);
$descStmt->execute();
$desc = $descStmt->get_result()->fetch_assoc()['description'] ?? '';
$descStmt->close();

$task_text = strtolower(trim($desc));
$isEndShift = ((int)$task_description_id === 11) || strpos($task_text, 'end shift') !== false;

// ---------------------------------------------------------
// Rejection
// ---------------------------------------------------------
if ($newStatusLower === 'rejected') {
    $upd = $conn->prepare("\n        UPDATE task_insertion_requests\n        SET status='Rejected', processed_by=?, processed_by_role=?, processed_at=NOW()\n        WHERE request_uid=?\n    ");
    $upd->bind_param('iss', $processed_by, $role, $request_uid);
    $upd->execute();
    $upd->close();

    echo json_encode(['success' => true, 'message' => 'Request rejected.']);
    exit;
}

if ($newStatusLower !== 'approved') {
    echo json_encode(['success' => false, 'message' => 'Invalid status value.']);
    exit;
}

$table = 'task_logs';

// ---------------------------------------------------------
// Load shift logs
// ---------------------------------------------------------
$logsStmt = $conn->prepare("\n    SELECT tl.*, td.description AS task_description_text\n    FROM {$table} tl\n    LEFT JOIN task_descriptions td ON td.id = tl.task_description_id\n    WHERE tl.user_id=? AND tl.work_date=?\n    ORDER BY tl.id ASC\n");
$logsStmt->bind_param('is', $user_id, $work_date);
$logsStmt->execute();
$logs = $logsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$logsStmt->close();

// call_time
$call_time = null;
foreach ($logs as $log) {
    if (!empty($log['call_time'])) {
        $call_time = floorToMinute($log['call_time']);
        break;
    }
}
$call_time = $call_time ?: '00:00:00';

// ---------------------------------------------------------
// Build chronological segments.
// This is the heart of the midnight-aware logic.
// ---------------------------------------------------------
$segments = [];

foreach ($logs as $log) {
    $st = floorToMinute($log['start_time'] ?? null);
    if (!$st) continue;

    $sd = !empty($log['date']) ? $log['date'] : $work_date;
    $startDT = makeDT($sd, $st);

    $et = floorToMinute($log['end_time'] ?? null);
    if (!$et) {
        $segments[] = [
            'open' => true,
            'log' => $log,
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
        'open' => false,
        'log' => $log,
        'startDT' => $startDT,
        'endDT' => $endDT
    ];
}

usort($segments, function ($a, $b) {
    $cmp = $a['startDT']->getTimestamp() <=> $b['startDT']->getTimestamp();
    if ($cmp !== 0) return $cmp;
    return ((int)$a['log']['id']) <=> ((int)$b['log']['id']);
});

// ---------------------------------------------------------
// Determine request start DateTime.
// Prefer the affected current segment because that is the most
// reliable context after a previous insertion split the shift.
// ---------------------------------------------------------
$reqStartDT = null;
$affectedSeg = null;

if ($affected_log_id) {
    foreach ($segments as $seg) {
        if ((int)$seg['log']['id'] === $affected_log_id) {
            $affectedSeg = $seg;
            break;
        }
    }
}

if ($affectedSeg) {
    // Start belongs to the same calendar date as the segment when it is inside it.
    $candidate = makeDT($affectedSeg['startDT']->format('Y-m-d'), $start_time_req);

    // For an overnight segment, a clock time lower than its start clock is next day.
    if ($candidate < $affectedSeg['startDT']) {
        $candidate->modify('+1 day');
    }

    $reqStartDT = $candidate;
} else {
    // Normal shift-calendar fallback.
    $start_date_req = ($start_time_req < $call_time) ? addDays($work_date, 1) : $work_date;
    $reqStartDT = makeDT($start_date_req, $start_time_req);

    // Forgot-first: if this is before the first task, anchor to first task's date.
    foreach ($segments as $seg) {
        if ($seg['open']) continue;
        if ($reqStartDT < $seg['startDT']) {
            $reqStartDT = makeDT($seg['startDT']->format('Y-m-d'), $start_time_req);
            break;
        }
        break;
    }
}

// ---------------------------------------------------------
// Find containing/current segment and next chronological task.
// We deliberately search the CURRENT segments, so after the first split,
// a later insertion targets the appropriate continuation instead of the
// original overnight row.
// ---------------------------------------------------------
$container = null;
$nextTask = null;

foreach ($segments as $seg) {
    if ($seg['open']) {
        if ($reqStartDT >= $seg['startDT'] && (!$container || $seg['startDT'] > $container['startDT'])) {
            $container = $seg;
        }
        continue;
    }

    if ($reqStartDT >= $seg['startDT'] && $reqStartDT < $seg['endDT']) {
        $container = $seg;
        break;
    }
}

foreach ($segments as $seg) {
    if ($seg['startDT'] > $reqStartDT) {
        $nextTask = $seg;
        break;
    }
}

// ---------------------------------------------------------
// Resolve request end.
// ---------------------------------------------------------
$reqEndDT = null;

if (!$isEndShift) {
    if ($end_time_req !== null) {
        // Prefer explicitly stored end_date from request.
        if (!empty($req_end_date_raw)) {
            $reqEndDT = makeDT($req_end_date_raw, $end_time_req);
        } else {
            $endDate = $reqStartDT->format('Y-m-d');
            if ($end_time_req < $reqStartDT->format('H:i:s')) {
                $endDate = addDays($endDate, 1);
            }
            $reqEndDT = makeDT($endDate, $end_time_req);
        }
    } else {
        // Safety fallback: NULL means next chronological task.
        if ($nextTask) {
            $reqEndDT = clone $nextTask['startDT'];
        }
    }

    if (!$reqEndDT) {
        // Only an open split may legitimately remain open.
        if (!$container || !$container['open']) {
            echo json_encode(['success' => false, 'message' => 'Unable to determine the inserted task end time.']);
            exit;
        }
    }

    if ($reqEndDT && $reqEndDT <= $reqStartDT) {
        throw new Exception('Invalid request time range: end must be after start.');
    }
}

$conn->begin_transaction();

try {
    $remarks = 'Inserted via approved request (' . $request_uid . ')';

    $markApproved = function () use ($conn, $processed_by, $role, $request_uid) {
        $u = $conn->prepare("\n            UPDATE task_insertion_requests\n            SET status='Approved', processed_by=?, processed_by_role=?, processed_at=NOW()\n            WHERE request_uid=?\n        ");
        $u->bind_param('iss', $processed_by, $role, $request_uid);
        $u->execute();
        $u->close();
    };

    // =========================================================
    // END SHIFT
    // =========================================================
    if ($isEndShift) {
        // End Shift itself is a point event. Its calendar date is derived
        // from the shift timeline, not blindly from work_date.
        $endShiftDate = ($start_time_req < $call_time)
            ? addDays($work_date, 1)
            : $work_date;

        // If an open task is being closed, use its actual calendar start.
        $open = null;
        foreach ($segments as $seg) {
            if ($seg['open'] && $reqStartDT >= $seg['startDT']) {
                if (!$open || $seg['startDT'] > $open['startDT']) {
                    $open = $seg;
                }
            }
        }

        if ($open) {
            $openId = (int)$open['log']['id'];
            $mins = diffMinutes($open['startDT'], $reqStartDT);
            $dur = fmtDurationMinutes($mins);

            $endT = $reqStartDT->format('H:i:s');
            $endD = $reqStartDT->format('Y-m-d');
            $up = $conn->prepare("\n                UPDATE {$table}\n                SET end_time=?, end_date=?, total_duration=?\n                WHERE id=? AND user_id=? AND work_date=?\n            ");
            $up->bind_param('sssiis', $endT, $endD, $dur, $openId, $user_id, $work_date);
            $up->execute();
            $up->close();
        }

        $ins = $conn->prepare("\n            INSERT INTO {$table}\n              (user_id, work_mode_id, task_description_id, date, work_date,\n               start_time, end_time, end_date, total_duration, remarks, call_time)\n            VALUES (?, ?, ?, ?, ?, ?, ?, ?, '00:00:00', ?, ?)\n        ");

        $d = $reqStartDT->format('Y-m-d');
        $t = $reqStartDT->format('H:i:s');
        $ins->bind_param(
            'iiisssssss',
            $user_id,
            $work_mode_id,
            $task_description_id,
            $d,
            $work_date,
            $t,
            $t,
            $d,
            $remarks,
            $call_time
        );
        $ins->execute();
        $ins->close();

        $markApproved();
        $conn->commit();

        echo json_encode([
            'success' => true,
            'message' => 'End Shift approved (midnight-aware).',
            'did_close_shift' => (bool)$open
        ]);
        exit;
    }

    // =========================================================
    // OPEN SPLIT
    // =========================================================
    if (!$reqEndDT) {
        if (!$container || !$container['open']) {
            throw new Exception('No open task found to split.');
        }

        $openId = (int)$container['log']['id'];
        $openStart = $container['startDT'];
        if ($reqStartDT <= $openStart) {
            throw new Exception('Open insertion must start after the existing open task.');
        }

        $mins = diffMinutes($openStart, $reqStartDT);
        $dur = fmtDurationMinutes($mins);
        $newEndT = $reqStartDT->format('H:i:s');
        $newEndD = $reqStartDT->format('Y-m-d');

        // Close the current open segment.
        $up = $conn->prepare("\n            UPDATE {$table}\n            SET end_time=?, end_date=?, total_duration=?\n            WHERE id=? AND user_id=? AND work_date=?\n        ");
        $up->bind_param('sssiis', $newEndT, $newEndD, $dur, $openId, $user_id, $work_date);
        $up->execute();
        $up->close();

        // Insert the new open task.
        $sd = $reqStartDT->format('Y-m-d');
        $st = $reqStartDT->format('H:i:s');
        $ins = $conn->prepare("\n            INSERT INTO {$table}\n              (user_id, work_mode_id, task_description_id, date, work_date,\n               start_time, end_time, end_date, total_duration, remarks, call_time)\n            VALUES (?, ?, ?, ?, ?, ?, NULL, NULL, NULL, ?, ?)\n        ");
        $ins->bind_param('iiisssss', $user_id, $work_mode_id, $task_description_id, $sd, $work_date, $st, $remarks, $call_time);
        $ins->execute();
        $ins->close();

        $markApproved();
        $conn->commit();

        echo json_encode(['success' => true, 'message' => 'Open split approved (midnight-aware).', 'did_close_shift' => false]);
        exit;
    }

    // =========================================================
    // EXPLICIT / INFERRED CLOSED INSERTION
    // =========================================================
    if ($reqEndDT <= $reqStartDT) {
        throw new Exception('Invalid request time range.');
    }

    // If there is a containing task, the inserted task must remain inside it.
    if ($container && !$container['open']) {
        if ($reqStartDT < $container['startDT'] || $reqEndDT > $container['endDT']) {
            throw new Exception('The inserted task extends outside the current task segment.');
        }
    }

    // Reject overlap with another existing closed task, unless that task is the container.
    foreach ($segments as $seg) {
        if ($seg['open']) continue;
        $id = (int)$seg['log']['id'];
        if ($container && $id === (int)$container['log']['id']) continue;
        if (overlaps($seg['startDT'], $seg['endDT'], $reqStartDT, $reqEndDT)) {
            throw new Exception('The requested insertion overlaps an existing task.');
        }
    }

    // ---------------------------------------------------------
    // CASE A: inside a CLOSED container
    // ---------------------------------------------------------
    if ($container && !$container['open']) {
        $original = $container['log'];
        $originalId = (int)$original['id'];
        $containerStart = $container['startDT'];
        $containerEnd = $container['endDT'];

        $hasLeft = $reqStartDT > $containerStart;

        // -----------------------------------------------------
        // 1. Shorten the containing/previous task at insertion start.
        // Keep its existing row ID and metadata.
        // -----------------------------------------------------
        if ($hasLeft) {
            $leftDur = durationString($containerStart, $reqStartDT);
            $leftEndT = $reqStartDT->format('H:i:s');
            $leftEndD = $reqStartDT->format('Y-m-d');

            $up = $conn->prepare("\n                UPDATE {$table}\n                SET end_time=?, end_date=?, total_duration=?\n                WHERE id=? AND user_id=? AND work_date=?\n            ");
            $up->bind_param('sssiis', $leftEndT, $leftEndD, $leftDur, $originalId, $user_id, $work_date);
            $up->execute();
            $up->close();
        }

        // -----------------------------------------------------
        // 2. Insert the requested task.
        // -----------------------------------------------------
        $reqSd = $reqStartDT->format('Y-m-d');
        $reqSt = $reqStartDT->format('H:i:s');
        $reqEd = $reqEndDT->format('Y-m-d');
        $reqEt = $reqEndDT->format('H:i:s');
        $reqDur = durationString($reqStartDT, $reqEndDT);

        $ins = $conn->prepare("\n            INSERT INTO {$table}\n              (user_id, work_mode_id, task_description_id, date, work_date,\n               start_time, end_time, end_date, total_duration, remarks, call_time)\n            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)\n        ");
        $ins->bind_param(
            'iiissssssss',
            $user_id,
            $work_mode_id,
            $task_description_id,
            $reqSd,
            $work_date,
            $reqSt,
            $reqEt,
            $reqEd,
            $reqDur,
            $remarks,
            $call_time
        );
        $ins->execute();
        $ins->close();

        // -----------------------------------------------------
        // 3. Move the next chronological task to the inserted
        //    task's end. Do not create a right-side continuation
        //    of the previous task.
        //
        //    End Shift is a point event, so move BOTH start/end.
        //    A normal task moves its start but retains its end.
        // -----------------------------------------------------
        $nextRow = null;
        $nextRowStartDT = null;

        foreach ($logs as $candidateLog) {
            $candidateId = (int)$candidateLog['id'];
            if ($candidateId === $originalId) {
                continue;
            }

            $candidateStartTime = floorToMinute($candidateLog['start_time'] ?? null);
            if (!$candidateStartTime) {
                continue;
            }

            $candidateStartDate = !empty($candidateLog['date'])
                ? $candidateLog['date']
                : $work_date;
            $candidateStartDT = makeDT($candidateStartDate, $candidateStartTime);

            // Only consider tasks at/after the original container's end.
            if ($candidateStartDT < $containerEnd) {
                continue;
            }

            if ($nextRowStartDT === null || $candidateStartDT < $nextRowStartDT) {
                $nextRow = $candidateLog;
                $nextRowStartDT = $candidateStartDT;
            }
        }

        if ($nextRow !== null) {
            $nextId = (int)$nextRow['id'];
            $nextDescription = strtolower(trim($nextRow['task_description_text'] ?? ''));
            $nextIsEndShift =
                ((int)$nextRow['task_description_id'] === 11) ||
                (strpos($nextDescription, 'end shift') !== false);

            $newNextDate = $reqEndDT->format('Y-m-d');
            $newNextTime = $reqEndDT->format('H:i:s');

            if ($nextIsEndShift) {
                // End Shift must remain a zero-duration point event.
                $upNext = $conn->prepare("\n                    UPDATE {$table}\n                    SET date=?, start_time=?, end_time=?, end_date=?, total_duration='00:00:00'\n                    WHERE id=? AND user_id=? AND work_date=?\n                ");
                $upNext->bind_param(
                    'ssssiis',
                    $newNextDate,
                    $newNextTime,
                    $newNextTime,
                    $newNextDate,
                    $nextId,
                    $user_id,
                    $work_date
                );
                $upNext->execute();
                $upNext->close();
            } else {
                // For an ordinary next task, move only its start boundary.
                // Preserve its original end (including its calendar date).
                $nextEndTime = floorToMinute($nextRow['end_time'] ?? null);

                if ($nextEndTime !== null) {
                    $nextEndDate = !empty($nextRow['end_date'])
                        ? $nextRow['end_date']
                        : $nextRow['date'];
                    if (!$nextEndDate) {
                        $nextEndDate = $nextRowStartDT->format('Y-m-d');
                    }
                    if ($nextEndDate === $nextRowStartDT->format('Y-m-d') && $nextEndTime < $nextRowStartDT->format('H:i:s')) {
                        $nextEndDate = addDays($nextEndDate, 1);
                    }

                    $nextEndDT = makeDT($nextEndDate, $nextEndTime);
                    if ($reqEndDT >= $nextEndDT) {
                        throw new Exception('The inserted task ends at or after the next task ends. The next task cannot be moved without creating an invalid duration.');
                    }

                    $nextDuration = durationString($reqEndDT, $nextEndDT);
                    $upNext = $conn->prepare("\n                        UPDATE {$table}\n                        SET date=?, start_time=?, total_duration=?\n                        WHERE id=? AND user_id=? AND work_date=?\n                    ");
                    $upNext->bind_param(
                        'sssiis',
                        $newNextDate,
                        $newNextTime,
                        $nextDuration,
                        $nextId,
                        $user_id,
                        $work_date
                    );
                    $upNext->execute();
                    $upNext->close();
                } else {
                    // If the next task is genuinely open, move its start only.
                    $upNext = $conn->prepare("\n                        UPDATE {$table}\n                        SET date=?, start_time=?\n                        WHERE id=? AND user_id=? AND work_date=?\n                    ");
                    $upNext->bind_param(
                        'ssiis',
                        $newNextDate,
                        $newNextTime,
                        $nextId,
                        $user_id,
                        $work_date
                    );
                    $upNext->execute();
                    $upNext->close();
                }
            }
        }

        $markApproved();
        $conn->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Approved: inserted task, shortened the previous task, and adjusted the next task boundary (midnight-aware).',
            'did_split' => false,
            'container_id' => $originalId
        ]);
        exit;
    }

    // ---------------------------------------------------------
    // CASE B: pure gap insertion between existing tasks
    // ---------------------------------------------------------
    $sd = $reqStartDT->format('Y-m-d');
    $st = $reqStartDT->format('H:i:s');
    $ed = $reqEndDT->format('Y-m-d');
    $et = $reqEndDT->format('H:i:s');
    $dur = durationString($reqStartDT, $reqEndDT);

    $ins = $conn->prepare("\n        INSERT INTO {$table}\n          (user_id, work_mode_id, task_description_id, date, work_date,\n           start_time, end_time, end_date, total_duration, remarks, call_time)\n        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)\n    ");
    $ins->bind_param(
        'iiissssssss',
        $user_id,
        $work_mode_id,
        $task_description_id,
        $sd,
        $work_date,
        $st,
        $et,
        $ed,
        $dur,
        $remarks,
        $call_time
    );
    $ins->execute();
    $ins->close();

    $markApproved();
    $conn->commit();

    echo json_encode(['success' => true, 'message' => 'Approved: inserted into chronological gap (midnight-aware).']);
} catch (Throwable $e) {
    $conn->rollback();
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}

$conn->close();
