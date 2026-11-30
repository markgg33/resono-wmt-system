
<?php

session_start();

require 'connection_db.php';

header('Content-Type: application/json');
date_default_timezone_set('Asia/Manila');

ini_set('display_errors', '0');
error_reporting(E_ALL);

$user_id = $_SESSION['user_id'] ?? null;

if (!$user_id) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Session expired. Please login again.'
    ]);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid request payload.'
    ]);
    exit;
}

/**
 * Normalize times to HH:MM:00.
 */
function floorToMinute(?string $time): ?string
{
    if ($time === null) {
        return null;
    }

    $time = trim($time);

    if ($time === '' || $time === '--') {
        return null;
    }

    if (preg_match('/^\d{2}:\d{2}$/', $time)) {
        $time .= ':00';
    } elseif (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
        $time = substr($time, 0, 5) . ':00';
    } else {
        return null;
    }

    $dt = DateTime::createFromFormat('!H:i:s', $time);

    return ($dt && $dt->format('H:i:s') === $time)
        ? $time
        : null;
}

$previous_task_id = $data['previous_task_id'] ?? null;

$work_mode_id = $data['work_mode_id'] ?? null;
$task_description_id = $data['task_description_id'] ?? null;

// Always use Philippine server date for the actual tagging date.
$server_date = date('Y-m-d');

$date = $server_date;

// A new shift defaults to today's work date.
// Existing shifts will inherit their work_date below.
$work_date = $server_date;

$start_time = floorToMinute($data['start_time'] ?? null);
$call_time = floorToMinute($data['call_time'] ?? null);

$remarks = $data['remarks'] ?? '';

$insert_end_time = !empty($data['end_time'])
    ? floorToMinute($data['end_time'])
    : null;

$insert_end_date = $data['end_date'] ?? null;

/**
 * Existing system convention:
 * task_description_id = 11 means End Shift.
 */
$isEndShift = ((int)$task_description_id === 11);

if (
    !$work_mode_id ||
    !$task_description_id ||
    !$start_time
) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Missing required fields or invalid time.'
    ]);
    exit;
}

/**
 * Validate dates.
 */
foreach (
    [
        'date' => $date,
        'work_date' => $work_date
    ] as $field => $value
) {
    $dt = DateTime::createFromFormat('!Y-m-d', $value);

    if (!$dt || $dt->format('Y-m-d') !== $value) {
        echo json_encode([
            'status' => 'error',
            'message' => "Invalid {$field}."
        ]);
        exit;
    }
}

if ($isEndShift) {
    // The End Shift tag belongs to the current calendar date.
    $insert_end_time = $insert_end_time ?? $start_time;
    $insert_end_date = $insert_end_date ?? $date;
}

$closedTask = null;
$insertedId = null;

$conn->begin_transaction();

try {

    /*
 * ======================================================
 * 1. FIND AND LOCK THE PREVIOUS OPEN TASK
 * ======================================================
 */

    if (!$isEndShift && !empty($previous_task_id)) {

        $stmt = $conn->prepare("
        SELECT
            id,
            date,
            work_date,
            start_time,
            end_time,
            task_description_id
        FROM task_logs
        WHERE id = ?
          AND user_id = ?
          AND end_time IS NULL
        FOR UPDATE
    ");

        $previous_task_id = (int)$previous_task_id;

        $stmt->bind_param(
            'ii',
            $previous_task_id,
            $user_id
        );

        $stmt->execute();

        $closedTask = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$closedTask) {
            throw new Exception(
                'Previous task not found or is already closed.'
            );
        }

        // Continue using the previous task's work date.
        // This preserves the original date for overnight shifts.
        $work_date = $closedTask['work_date']
            ?: $closedTask['date'];
    }

    /*
 * End Shift:
 * Only close an open task belonging to the current work session.
 */

    if ($isEndShift) {

        $stmt = $conn->prepare("
        SELECT
            id,
            date,
            work_date,
            start_time,
            end_time,
            task_description_id
        FROM task_logs
        WHERE user_id = ?
          AND end_time IS NULL
          AND task_description_id <> 11
        ORDER BY
            date DESC,
            start_time DESC,
            id DESC
        LIMIT 1
        FOR UPDATE
    ");

        $stmt->bind_param('i', $user_id);

        $stmt->execute();

        $closedTask = $stmt->get_result()->fetch_assoc();

        $stmt->close();
    }

    /*
     * ======================================================
     * 2. CLOSE THE PREVIOUS TASK
     * ======================================================
     */

    $closedTaskId = null;
    $closedTaskDate = null;
    $closedTaskWorkDate = null;

    if ($closedTask) {

        $closedTaskId = (int)$closedTask['id'];
        $closedTaskDate = $closedTask['date'];
        $closedTaskWorkDate =
            $closedTask['work_date'] ?: $closedTask['date'];

        $previousStartTime = floorToMinute(
            $closedTask['start_time']
        );

        if (!$previousStartTime) {
            throw new Exception(
                'The previous task has an invalid start time.'
            );
        }

        $previousStartDate = $closedTask['date'];

        /*
         * The current tag's date is the real end date.
         * Do not assume that every task ends the same day
         * or the next day.
         */
        $previousEndDate = $date;
        $previousEndTime = $start_time;

        if ($previousEndDate < $previousStartDate) {
            throw new Exception(
                'The end date cannot be earlier than the task start date.'
            );
        }

        $startDT = new DateTime(
            $previousStartDate . ' ' . $previousStartTime
        );

        $endDT = new DateTime(
            $previousEndDate . ' ' . $previousEndTime
        );

        $diffSeconds =
            $endDT->getTimestamp() - $startDT->getTimestamp();

        if ($diffSeconds < 0) {
            throw new Exception(
                'The end time is earlier than the task start time.'
            );
        }

        $diffMinutes = intdiv($diffSeconds, 60);

        $totalDuration = sprintf(
            '%02d:%02d:00',
            intdiv($diffMinutes, 60),
            $diffMinutes % 60
        );

        $upd = $conn->prepare("
            UPDATE task_logs
            SET
                end_time = ?,
                end_date = ?,
                total_duration = ?
            WHERE id = ?
              AND user_id = ?
              AND work_date = ?
              AND end_time IS NULL
        ");

        $upd->bind_param(
            'sssiis',
            $previousEndTime,
            $previousEndDate,
            $totalDuration,
            $closedTaskId,
            $user_id,
            $closedTaskWorkDate
        );

        if (!$upd->execute()) {
            throw new Exception($upd->error);
        }

        if ($upd->affected_rows !== 1) {
            $upd->close();

            throw new Exception(
                'The previous task could not be closed. Please reload and try again.'
            );
        }

        $upd->close();

        /*
         * An End Shift record should carry the same work_date
         * as the open task it closes.
         */
        if ($isEndShift) {
            $work_date = $closedTaskWorkDate;
        }
    } elseif ($isEndShift) {

        /*
         * Do not silently insert End Shift if there is no
         * eligible open task to close.
         */
        throw new Exception(
            'No open task was found to close. Please reload the tracker and try again.'
        );
    }

    /*
     * ======================================================
     * 3. INSERT THE NEW TASK / END SHIFT RECORD
     * ======================================================
     */

    $totalDurationInsert = $insert_end_time !== null
        ? '00:00:00'
        : null;

    $ins = $conn->prepare("
        INSERT INTO task_logs
        (
            user_id,
            work_mode_id,
            task_description_id,
            date,
            work_date,
            start_time,
            call_time,
            remarks,
            end_time,
            end_date,
            total_duration
        )
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $ins->bind_param(
        'iiissssssss',
        $user_id,
        $work_mode_id,
        $task_description_id,
        $date,
        $work_date,
        $start_time,
        $call_time,
        $remarks,
        $insert_end_time,
        $insert_end_date,
        $totalDurationInsert
    );

    if (!$ins->execute()) {
        throw new Exception($ins->error);
    }

    $insertedId = $ins->insert_id;

    $ins->close();

    /*
     * ======================================================
     * 4. COMMIT
     * ======================================================
     */

    $conn->commit();

    echo json_encode([
        'status' => 'success',
        'inserted_id' => $insertedId,
        'closed_task_id' => $closedTaskId,
        'closed_task_date' => $closedTaskDate,
        'closed_task_work_date' => $closedTaskWorkDate,
        'closed_task_end_date' => $closedTask
            ? $date
            : null
    ]);
} catch (Throwable $e) {

    $conn->rollback();

    error_log('switch_task.php error: ' . $e->getMessage());

    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage()
    ]);
}

$conn->close();
