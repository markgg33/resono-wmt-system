<?php

session_start();

require '../connection_db.php';

header('Content-Type: application/json');

// ============================================================
// VALIDATE SESSION
// ============================================================

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized'
    ]);
    exit;
}

$user_id = (int) $_SESSION['user_id'];
$role = strtolower($_SESSION['role']);

// ============================================================
// GET POST DATA
// ============================================================

$request_uid = $_POST['request_uid'] ?? null;
$work_mode_id = $_POST['work_mode_id'] ?? null;
$task_description_id = $_POST['task_description_id'] ?? null;
$start_time = $_POST['start_time'] ?? null;

// End time is OPTIONAL.
// Convert empty string to NULL.
$end_time = isset($_POST['end_time'])
    ? trim($_POST['end_time'])
    : null;

if ($end_time === '') {
    $end_time = null;
}

$reason = $_POST['reason'] ?? null;

// ============================================================
// VALIDATE REQUIRED FIELDS
// ============================================================

if (
    !$request_uid ||
    !$work_mode_id ||
    !$task_description_id ||
    !$start_time ||
    !$reason
) {
    echo json_encode([
        'success' => false,
        'message' => 'Missing required fields'
    ]);
    exit;
}

// ============================================================
// GET EXISTING REQUEST
// ============================================================

$stmt = $conn->prepare("
    SELECT
        user_id,
        status
    FROM task_insertion_requests
    WHERE request_uid = ?
");

$stmt->bind_param("s", $request_uid);
$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo json_encode([
        'success' => false,
        'message' => 'Request not found'
    ]);
    exit;
}

$request = $result->fetch_assoc();

$requester_id = (int) $request['user_id'];
$current_status = $request['status'];

// ============================================================
// ONLY PENDING REQUESTS CAN BE EDITED
// ============================================================

if ($current_status !== 'Pending') {
    echo json_encode([
        'success' => false,
        'message' => 'Only pending requests can be edited'
    ]);
    exit;
}

// ============================================================
// CHECK EDIT PERMISSIONS
// ============================================================

$canEdit = false;

// Admin / Executive / HR
if (in_array($role, ['admin', 'executive', 'hr'])) {

    $canEdit = true;

}

// Supervisor
elseif ($role === 'supervisor' || $role === 'manager-supervisor') {

    $deptCheck = $conn->prepare("
        SELECT 1
        FROM user_departments ud
        WHERE ud.user_id = ?
        AND ud.department_id IN (
            SELECT department_id
            FROM user_departments
            WHERE user_id = ?
        )
        LIMIT 1
    ");

    $deptCheck->bind_param(
        "ii",
        $requester_id,
        $user_id
    );

    $deptCheck->execute();

    $dResult = $deptCheck->get_result();

    if ($dResult->num_rows > 0) {
        $canEdit = true;
    }

    $deptCheck->close();

}

// Regular user
elseif ($role === 'user') {

    if ($user_id === $requester_id) {
        $canEdit = true;
    }

}

// ============================================================
// PERMISSION DENIED
// ============================================================

if (!$canEdit) {

    echo json_encode([
        'success' => false,
        'message' => 'You do not have permission to edit this request'
    ]);

    exit;
}

// ============================================================
// UPDATE REQUEST
// ============================================================
//
// IMPORTANT:
// Do NOT include updated_at here unless the table actually
// contains an updated_at column.
//
// End time can be NULL.
// ============================================================

$updateStmt = $conn->prepare("
    UPDATE task_insertion_requests
    SET
        work_mode_id = ?,
        task_description_id = ?,
        start_time = ?,
        end_time = ?,
        reason = ?
    WHERE request_uid = ?
");

if (!$updateStmt) {

    echo json_encode([
        'success' => false,
        'message' => 'Failed to prepare update: ' . $conn->error
    ]);

    exit;
}

$updateStmt->bind_param(
    "iissss",
    $work_mode_id,
    $task_description_id,
    $start_time,
    $end_time,
    $reason,
    $request_uid
);

// ============================================================
// EXECUTE UPDATE
// ============================================================

if ($updateStmt->execute()) {

    echo json_encode([
        'success' => true,
        'message' => 'Task insertion request updated successfully'
    ]);

} else {

    echo json_encode([
        'success' => false,
        'message' => 'Failed to update request: ' . $updateStmt->error
    ]);
}

// ============================================================
// CLEANUP
// ============================================================

$updateStmt->close();
$stmt->close();
$conn->close();