<?php

//WORKING VERSION
/*
session_start();
require '../connection_db.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["status" => "error", "message" => "Invalid request method."]);
    exit;
}

// Get logged-in user info
$user_id   = $_SESSION['user_id'] ?? null;
$userRole  = $_SESSION['role'] ?? 'user';

$data = json_decode(file_get_contents('php://input'), true);
$id            = $data['id'] ?? null;
$tracker_date  = $data['tracker_date'] ?? '';
$hours         = $data['hours'] ?? '';
$reason        = trim($data['reason'] ?? '');
$recipient_id  = $data['recipient_id'] ?? '';

if (!$id || !$tracker_date || !$hours || !$reason || !$recipient_id) {
    echo json_encode(['status' => 'error', 'message' => 'Missing required fields.']);
    exit;
}

// Validate hours format HH:MM
if (!preg_match('/^(\d{1,2}):([0-5][0-9])$/', $hours, $matches)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid hours format. Use HH:MM.']);
    exit;
}
$hoursFormatted = sprintf('%02d:%02d:00', $matches[1], $matches[2]);

// Regular user: check ownership and pending status
if ($userRole === 'user') {
    $statusCheck = $conn->prepare("SELECT status FROM ot_requests WHERE id = ? AND user_id = ?");
    $statusCheck->bind_param("ii", $id, $user_id);
    $statusCheck->execute();
    $statusResult = $statusCheck->get_result()->fetch_assoc();
    $statusCheck->close();

    if (!$statusResult) {
        echo json_encode(['status' => 'error', 'message' => 'OT request not found or not owned by you.']);
        exit;
    }

    if ($statusResult['status'] !== 'pending') {
        echo json_encode(['status' => 'error', 'message' => 'Cannot edit approved/rejected request.']);
        exit;
    }

    // Update query for regular user
    $stmt = $conn->prepare("
        UPDATE ot_requests
        SET tracker_date = ?, hours = ?, reason = ?, recipient_id = ?
        WHERE id = ? AND user_id = ?
    ");
    $stmt->bind_param("sssiii", $tracker_date, $hoursFormatted, $reason, $recipient_id, $id, $user_id);
} else {
    // Higher roles: update any OT request regardless of owner or status
    $stmt = $conn->prepare("
        UPDATE ot_requests
        SET tracker_date = ?, hours = ?, reason = ?, recipient_id = ?
        WHERE id = ?
    ");
    $stmt->bind_param("ssssi", $tracker_date, $hoursFormatted, $reason, $recipient_id, $id);
}

// Execute update
if ($stmt->execute()) {
    echo json_encode(['status' => 'success', 'message' => 'OT request updated successfully.']);
} else {
    echo json_encode(['status' => 'error', 'message' => 'Failed to update OT request.']);
}

$stmt->close();
$conn->close();
*/

// =====================================================
// OT BACKEND VERSION IDENTIFICATION
// =====================================================

define('OT_BACKEND_VERSION', 'OT-UPDATE-2026-11-24-V2-LOCAL');

header('X-OT-Backend-Version: ' . OT_BACKEND_VERSION);

//8hrs and 15 mins excess OT Ruling
session_start();
require '../connection_db.php';
require_once __DIR__ . '/ot_validation_helpers.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(["status" => "error", "message" => "Invalid request method."]);
    exit;
}

// Get logged-in user info
$user_id =
    (int)($_SESSION['user_id'] ?? 0);

$userRole =
    strtolower(
        trim($_SESSION['role'] ?? 'user')
    );

$data = json_decode(file_get_contents('php://input'), true);
$id            = $data['id'] ?? null;
$tracker_date  = $data['tracker_date'] ?? '';
$hours         = $data['hours'] ?? '';
$reason        = trim($data['reason'] ?? '');
$recipient_id  = $data['recipient_id'] ?? '';

if (!$id || !$tracker_date || !$hours || !$reason || !$recipient_id) {
    echo json_encode(['status' => 'error', 'message' => 'Missing required fields.']);
    exit;
}

// =====================================================
// NORMALIZE DATE
// =====================================================

$id = (int)$id;

$timestamp = strtotime($tracker_date);

if (
    $timestamp === false ||
    date('Y-m-d', $timestamp) === '1970-01-01'
) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Invalid tracker date.'
    ]);

    exit;
}

$tracker_date =
    date(
        'Y-m-d',
        $timestamp
    );

// Fetch request owner + current tracker_date (validate based on employee, not editor)
//$stmtOwner = $conn->prepare("SELECT user_id, tracker_date FROM ot_requests WHERE id = ? LIMIT 1");
$stmtOwner = $conn->prepare("
    SELECT
        user_id,
        requested_by,
        tracker_date,
        status,
        recipient_id,
        hours
    FROM ot_requests
    WHERE id = ?
    LIMIT 1
");
$stmtOwner->bind_param("i", $id);
$stmtOwner->execute();
$ownerRow = $stmtOwner->get_result()->fetch_assoc();
$stmtOwner->close();

if (!$ownerRow) {
    echo json_encode(['status' => 'error', 'message' => 'OT request not found.']);
    exit;
}

$requestOwnerId = (int)$ownerRow['user_id'];

$requestRequestedById =
    (int)($ownerRow['requested_by'] ?? 0);

$requestStatus =
    strtolower(
        trim($ownerRow['status'] ?? '')
    );

$currentRecipientId =
    (int)($ownerRow['recipient_id'] ?? 0);

$currentTrackerDate = !empty($ownerRow['tracker_date'])
    ? date('Y-m-d', strtotime($ownerRow['tracker_date']))
    : null;

// =====================================================
// ONLY PENDING REQUESTS CAN BE EDITED
// =====================================================

if ($requestStatus !== 'pending') {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Cannot edit an approved or rejected OT request.'
    ]);

    exit;
}

// Validate hours format HH:MM
if (!preg_match('/^(\d{1,2}):([0-5][0-9])$/', $hours, $matches)) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid hours format. Use HH:MM.']);
    exit;
}
$hoursFormatted = sprintf('%02d:%02d:00', $matches[1], $matches[2]);

// =====================================================
// EDIT AUTHORIZATION
// =====================================================
//
// user:
//     Can edit only their own OT.
//
// supervisor:
//     Can edit:
//       1. Their own OT
//       2. An OT they personally filed for another employee
//
//     Cannot edit another supervisor's request.
//
// admin / hr / executive:
//     Can edit any pending OT.
//
// =====================================================


$canEdit = false;

// -----------------------------------------------------
// REGULAR USER
// Can edit only their own pending OT request.
// -----------------------------------------------------
if ($userRole === 'user') {

    $canEdit = ($requestOwnerId === $user_id);
}

// -----------------------------------------------------
// SUPERVISOR
// Can edit a pending OT request if:
// 1. It is their own OT request; OR
// 2. They are the assigned recipient; OR
// 3. They share at least one department with the employee.
// -----------------------------------------------------
elseif ($userRole === 'supervisor') {

    // Own OT request
    if ($requestOwnerId === $user_id) {

        $canEdit = true;
    } else {

        // Assigned recipient can edit regardless of department.
        $canEdit = (
            $currentRecipientId > 0 &&
            $currentRecipientId === $user_id
        );

        // Otherwise, check whether they share a department.
        if (!$canEdit) {

            $deptStmt = $conn->prepare("
                SELECT 1
                FROM user_departments supervisor_dept
                INNER JOIN user_departments employee_dept
                    ON employee_dept.department_id =
                       supervisor_dept.department_id
                WHERE supervisor_dept.user_id = ?
                  AND employee_dept.user_id = ?
                LIMIT 1
            ");

            if ($deptStmt) {

                $deptStmt->bind_param(
                    "ii",
                    $user_id,
                    $requestOwnerId
                );

                $deptStmt->execute();

                $canEdit = (
                    $deptStmt->get_result()->num_rows > 0
                );

                $deptStmt->close();
            }
        }
    }
}

// -----------------------------------------------------
// ADMIN / HR / EXECUTIVE
// Can edit any pending OT request.
// -----------------------------------------------------
elseif (
    in_array(
        $userRole,
        ['admin', 'hr', 'executive', 'manager-supervisor'],
        true
    )
) {

    $canEdit = true;
}

// -----------------------------------------------------
// DENY UNAUTHORIZED EDITS
// -----------------------------------------------------
if (!$canEdit) {

    echo json_encode([
        'status' => 'error',
        'message' => 'You are not authorized to edit this overtime request.'
    ]);

    exit;
}


// =====================================================
// VALIDATE NEW RECIPIENT
// =====================================================
//
// Recipient must:
// - exist
// - be active
// - have an authorized approval role
//
// =====================================================

$recipientStmt = $conn->prepare("
    SELECT
        id,
        role,
        status
    FROM users
    WHERE id = ?
    LIMIT 1
");

$recipientStmt->bind_param(
    "i",
    $recipient_id
);

$recipientStmt->execute();

$recipientRow =
    $recipientStmt
    ->get_result()
    ->fetch_assoc();

$recipientStmt->close();


if (!$recipientRow) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Selected recipient was not found.'
    ]);

    exit;
}


$recipientRole =
    strtolower(
        trim($recipientRow['role'] ?? '')
    );

$recipientStatus =
    strtolower(
        trim($recipientRow['status'] ?? '')
    );


// -----------------------------------------------------
// Recipient must be active
// -----------------------------------------------------

if ($recipientStatus !== 'active') {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'The selected recipient is not active.'
    ]);

    exit;
}


// -----------------------------------------------------
// Recipient must be an authorized approver
// -----------------------------------------------------

if (
    !in_array(
        $recipientRole,
        [
            'supervisor',
            'admin',
            'hr',
            'executive',
            'manager-supervisor'
        ],
        true
    )
) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'The selected recipient is not authorized to approve this overtime request.'
    ]);

    exit;
}

// =====================================================
// RECIPIENT RULE FOR OT FILED FOR ANOTHER EMPLOYEE
// =====================================================
//
// If the person who filed the request is different
// from the employee the OT belongs to, this was an
// "other employee" request.
//
// Such requests must use:
//     Admin / HR / Executive
//
// =====================================================

if (
    $requestRequestedById > 0 &&
    $requestRequestedById !== $requestOwnerId
) {

    if (
        !in_array(
            $recipientRole,
            [
                'admin',
                'hr',
                'executive',
                'manager-supervisor'
            ],
            true
        )
    ) {

        echo json_encode([
            'status' => 'error',
            'message' =>
            'OT requests filed for another employee must be assigned to an Admin, HR, Executive, or Manager-Supervisor.'
        ]);

        exit;
    }
}

/* =====================================================
   VALIDATE OT HOURS AGAINST EXCESS PAID HOURS
=====================================================

// 1️⃣ Compute paid seconds for the day (similar to submit)
$shiftStmt = $conn->prepare("SELECT 1 FROM task_logs WHERE user_id=? AND date=? LIMIT 1");
$shiftStmt->bind_param("is", $user_id, $tracker_date);
$shiftStmt->execute();
$shiftStmt->store_result();
if ($shiftStmt->num_rows === 0) {
    echo json_encode(['status' => 'error', 'message' => 'No shift found on this date.']);
    exit;
}
$shiftStmt->close();

// Fetch logs for the day
$logStmt = $conn->prepare("
    SELECT work_mode_id, task_description_id, start_time, end_time
    FROM task_logs
    WHERE user_id=? AND date=?
");
$logStmt->bind_param("is", $user_id, $tracker_date);
$logStmt->execute();
$result = $logStmt->get_result();

$paidSeconds = 0;
$usedPaidBreak = 0;

// Preload production work modes
$productionWorkModes = [];
$modeQuery = $conn->query("SELECT id, name FROM work_modes");
while ($wm = $modeQuery->fetch_assoc()) {
    $name = strtolower($wm['name']);
    if (!in_array($name, ['offphone', 'training', 'break', 'personal', 'technical_error'])) {
        $productionWorkModes[] = (int)$wm['id'];
    }
}

while ($log = $result->fetch_assoc()) {
    if (!$log['end_time']) continue;
    $startTs = strtotime($log['start_time']);
    $endTs = strtotime($log['end_time']);
    if ($endTs < $startTs) $endTs += 86400;
    $duration = max(0, $endTs - $startTs);

    // Fetch description
    $desc = '';
    if ($log['task_description_id']) {
        $stmt = $conn->prepare("SELECT description FROM task_descriptions WHERE id=?");
        $stmt->bind_param("i", $log['task_description_id']);
        $stmt->execute();
        $desc = strtolower($stmt->get_result()->fetch_assoc()['description'] ?? '');
        $stmt->close();
    }

    // Work mode name
    $wmName = '';
    $stmt = $conn->prepare("SELECT name FROM work_modes WHERE id=?");
    $stmt->bind_param("i", $log['work_mode_id']);
    $stmt->execute();
    $wmName = strtolower($stmt->get_result()->fetch_assoc()['name'] ?? '');
    $stmt->close();

    if (
        strpos($desc, 'resono') !== false ||
        strpos($desc, 'training') !== false ||
        strpos($desc, 'offphone') !== false
    ) {
        $paidSeconds += $duration;
    } elseif (strpos($desc, 'away - break') !== false) {
        $remainingPaid = max(0, 1800 - $usedPaidBreak);
        if ($remainingPaid > 0) {
            $paid = min($duration, $remainingPaid);
            $paidSeconds += $paid;
            $usedPaidBreak += $paid;
        }
    } elseif (strpos($desc, 'system down') !== false || strpos($desc, 'system issue') !== false || $wmName === 'technical_error') {
        $paidSeconds += $duration;
    } else {
        if (in_array((int)$log['work_mode_id'], $productionWorkModes)) {
            $paidSeconds += $duration;
        }
    }
}

$logStmt->close();

$requiredPaidSeconds = 29700; // 8h 15m
if ($paidSeconds < $requiredPaidSeconds) {
    echo json_encode(['status'=>'error','message'=>'Paid hours are less than 8 hours 15 minutes. Cannot file OT.']);
    exit;
}

// Calculate excess
$excessPaidSeconds = $paidSeconds - $requiredPaidSeconds;
$requestedOTSeconds = $matches[1]*3600 + $matches[2]*60;

if ($requestedOTSeconds > $excessPaidSeconds) {
    $excessH = floor($excessPaidSeconds/3600);
    $excessM = floor(($excessPaidSeconds%3600)/60);
    echo json_encode([
        'status'=>'error',
        'message'=>"Requested OT exceeds allowable excess. Maximum: {$excessH}:".str_pad($excessM,2,'0',STR_PAD_LEFT)
    ]);
    exit;
}
     */


/* =====================================================
   VALIDATE OT HOURS AGAINST THEORETICAL PAID HOURS
   8:00 BASELINE — UPDATE MODE
===================================================== */

// Calculate requested OT duration in seconds.
$requestedOTSeconds =
    ((int)$matches[1] * 3600) +
    ((int)$matches[2] * 60);


// -----------------------------------------------------
// 1. COMPUTE THEORETICAL PAID HOURS
// -----------------------------------------------------

$paidSeconds = ot_compute_theoretical_paid_seconds(
    $conn,
    $requestOwnerId,
    $tracker_date
);

$requiredPaidSeconds = 8 * 3600;
$minOTSeconds = 15 * 60;


// -----------------------------------------------------
// 2. REQUIRE AT LEAST 8:00 THEORETICAL PAID HOURS
// -----------------------------------------------------

if ($paidSeconds < $requiredPaidSeconds) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'You cannot file overtime unless theoretical paid hours reach at least 8:00.'
    ]);

    exit;
}


// -----------------------------------------------------
// 3. CALCULATE THE DAILY OT CAP
// -----------------------------------------------------

$maxOTSeconds = max(
    0,
    $paidSeconds - $requiredPaidSeconds
);


// -----------------------------------------------------
// 4. GET OTHER COMMITTED OT REQUESTS
//
// IMPORTANT:
// Exclude the current request ID.
//
// This prevents the existing OT hours of the request
// being edited from consuming the available capacity.
//
// Pending and approved requests are counted by the
// shared helper. Rejected requests are excluded.
// -----------------------------------------------------

$alreadyCommittedSeconds = ot_sum_committed_ot_seconds(
    $conn,
    $requestOwnerId,
    $tracker_date,
    $id
);


// -----------------------------------------------------
// 5. CALCULATE REMAINING CAPACITY
// -----------------------------------------------------

$remainingOTSeconds = max(
    0,
    $maxOTSeconds - $alreadyCommittedSeconds
);

// =====================================================
// OT DEBUG INFORMATION
// =====================================================

$otDebug = [
    'backend_version' => OT_BACKEND_VERSION,
    'executed_file' => __FILE__,
    'php_version' => PHP_VERSION,

    'request_id' => $id,
    'employee_id' => $requestOwnerId,
    'tracker_date' => $tracker_date,

    'theoretical_paid_seconds' => $paidSeconds,
    'theoretical_paid_hours' => gmdate('H:i:s', $paidSeconds),

    'required_baseline_seconds' => $requiredPaidSeconds,
    'required_baseline_hours' => '08:00:00',

    'maximum_ot_seconds' => $maxOTSeconds,
    'maximum_ot_hours' => gmdate('H:i:s', $maxOTSeconds),

    'committed_ot_seconds' => $alreadyCommittedSeconds,
    'committed_ot_hours' => gmdate('H:i:s', $alreadyCommittedSeconds),

    'remaining_ot_seconds' => $remainingOTSeconds,
    'remaining_ot_hours' => gmdate('H:i:s', $remainingOTSeconds),

    'requested_ot_seconds' => $requestedOTSeconds,
    'requested_ot_hours' => gmdate('H:i:s', $requestedOTSeconds)
];


// -----------------------------------------------------
// 6. CHECK WHETHER CAPACITY REMAINS
// -----------------------------------------------------

if ($remainingOTSeconds <= 0) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'No overtime capacity remains for this date.'
    ]);

    exit;
}


// -----------------------------------------------------
// 7. PREVENT REQUEST FROM EXCEEDING REMAINING CAP
// -----------------------------------------------------

if ($requestedOTSeconds > $remainingOTSeconds) {

    $formatDuration = function ($seconds) {
        $hours = floor($seconds / 3600);
        $minutes = floor(($seconds % 3600) / 60);

        return sprintf('%d:%02d', $hours, $minutes);
    };

    echo json_encode([
        'status' => 'error',
        'message' =>
        'You can only file up to ' .
            $formatDuration($remainingOTSeconds) .
            ' more overtime for this date (' .
            $formatDuration($alreadyCommittedSeconds) .
            ' already pending or approved on other requests; daily OT cap ' .
            $formatDuration($maxOTSeconds) .
            ' above 8:00).'
    ]);

    exit;
}


// -----------------------------------------------------
// 8. APPLY THE 15-MINUTE MINIMUM RULE
//
// Exception:
// If the ENTIRE remaining capacity is below 15 minutes,
// allow the exact remaining amount.
//
// Example:
// Remaining capacity = 00:05
// Request = 00:05 -> ALLOWED
//
// Remaining capacity = 02:00
// Request = 00:05 -> DENIED
// -----------------------------------------------------

if (
    $remainingOTSeconds >= $minOTSeconds &&
    $requestedOTSeconds < $minOTSeconds
) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Minimum overtime duration is 15 minutes.'
    ]);

    exit;
}


/* =====================================================
   PREVENT MULTIPLE OT REQUESTS PER DAY (EDIT MODE)
===================================================== */
// Only block duplicates when the date is being changed.
if ($currentTrackerDate !== null && $tracker_date !== $currentTrackerDate) {
    $dupStmt = $conn->prepare("
    SELECT 1
    FROM ot_requests
    WHERE user_id = ?
      AND tracker_date = ?
      AND id != ?
      AND status IN ('pending', 'approved')
    LIMIT 1
");
    $dupStmt->bind_param("isi", $requestOwnerId, $tracker_date, $id);
    $dupStmt->execute();
    $dupStmt->store_result();

    if ($dupStmt->num_rows > 0) {
        echo json_encode([
            'status' => 'error',
            'message' => 'You already have another overtime request for this date.'
        ]);
        exit;
    }
    $dupStmt->close();
}


/* =====================================================
   UPDATE OT REQUEST
===================================================== */
/*if ($userRole === 'user') {
    $stmt = $conn->prepare("
        UPDATE ot_requests
        SET tracker_date=?, hours=?, reason=?, recipient_id=?
        WHERE id=? AND user_id=?
    ");
    $stmt->bind_param("sssiii", $tracker_date, $hoursFormatted, $reason, $recipient_id, $id, $user_id);
} else {
    $stmt = $conn->prepare("
        UPDATE ot_requests
        SET tracker_date=?, hours=?, reason=?, recipient_id=?
        WHERE id=?
    ");
    $stmt->bind_param("ssssi", $tracker_date, $hoursFormatted, $reason, $recipient_id, $id);
}*/

// =====================================================
// UPDATE OT REQUEST
// =====================================================

$stmt = $conn->prepare("
    UPDATE ot_requests
    SET
        tracker_date = ?,
        hours = ?,
        reason = ?,
        recipient_id = ?
    WHERE id = ?
      AND status = 'pending'
");

$stmt->bind_param(
    "sssii",
    $tracker_date,
    $hoursFormatted,
    $reason,
    $recipient_id,
    $id
);

if ($stmt->execute()) {

    echo json_encode([
        'status' => 'success',
        'message' => 'OT request updated successfully.',
        'debug' => $otDebug
    ]);
} else {

    echo json_encode([
        'status' => 'error',
        'message' => 'Failed to update OT request.',
        'debug' => $otDebug
    ]);
}

$stmt->close();
$conn->close();
