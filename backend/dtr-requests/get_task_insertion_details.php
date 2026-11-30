<?php
//WORKING VERSION
/*
session_start();
require '../connection_db.php';
header('Content-Type: application/json');

if (!isset($_GET['request_uid'])) {
    echo json_encode(['error' => 'Missing request_uid']);
    exit;
}

$request_uid = $_GET['request_uid'];

$stmt = $conn->prepare("
    SELECT 
        tir.request_uid,
        CONCAT(
            u.first_name, ' ',
            IF(u.middle_name IS NOT NULL AND u.middle_name != '', CONCAT(LEFT(u.middle_name, 1), '. '), ''),
            u.last_name
        ) AS requestor_name,
        tir.date AS task_date,
        tir.created_at AS request_created_at,
        tir.start_time,
        tir.end_time,
        tir.reason,
        tir.status,
        wm.name AS work_mode,
        td.description AS task_description
    FROM task_insertion_requests tir
    JOIN users u ON tir.user_id = u.id
    LEFT JOIN work_modes wm ON tir.work_mode_id = wm.id
    LEFT JOIN task_descriptions td ON tir.task_description_id = td.id
    WHERE tir.request_uid = ?
");

$stmt->bind_param("s", $request_uid);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows > 0) {
    $request = $result->fetch_assoc();
    echo json_encode($request);
} else {
    echo json_encode(['error' => 'Request not found']);
}

$stmt->close();
$conn->close();
*/

session_start();
require '../connection_db.php';
header('Content-Type: application/json');

if (!isset($_GET['request_uid'])) {
    echo json_encode(['error' => 'Missing request_uid']);
    exit;
}

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$user_id = $_SESSION['user_id'];
$role = strtolower($_SESSION['role']);
$request_uid = $_GET['request_uid'];

$stmt = $conn->prepare("
    SELECT 
        tir.request_uid,
        tir.user_id AS requester_id,
        tir.work_mode_id,
        tir.task_description_id,
        CONCAT(
            u.first_name, ' ',
            IF(u.middle_name IS NOT NULL AND u.middle_name != '', CONCAT(LEFT(u.middle_name, 1), '. '), ''),
            u.last_name
        ) AS requestor_name,
        tir.date AS task_date,
        tir.created_at AS request_created_at,
        tir.start_time,
        tir.end_time,
        tir.reason,
        tir.status,
        wm.name AS work_mode,
        td.description AS task_description
    FROM task_insertion_requests tir
    JOIN users u ON tir.user_id = u.id
    LEFT JOIN work_modes wm ON tir.work_mode_id = wm.id
    LEFT JOIN task_descriptions td ON tir.task_description_id = td.id
    WHERE tir.request_uid = ?
");

$stmt->bind_param("s", $request_uid);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo json_encode(['error' => 'Request not found']);
    exit;
}

$request = $result->fetch_assoc();

// ====================================================
// CHECK APPROVAL PERMISSIONS
// ====================================================
$isAllowedToApprove = false;

if (in_array($role, ['admin', 'executive', 'hr'], true)) {
    $isAllowedToApprove = true;
} elseif (in_array($role, ['supervisor', 'manager-supervisor'], true)) {

    // A supervisor cannot approve their own request.
    if ((int)$user_id !== (int)$request['requester_id']) {

        $deptCheck = $conn->prepare("
            SELECT 1
            FROM user_departments ud_requester
            INNER JOIN user_departments ud_approver
                ON ud_requester.department_id = ud_approver.department_id
            WHERE ud_requester.user_id = ?
              AND ud_approver.user_id = ?
            LIMIT 1
        ");

        $requesterId = (int)$request['requester_id'];
        $approverId = (int)$user_id;

        $deptCheck->bind_param("ii", $requesterId, $approverId);
        $deptCheck->execute();

        $isAllowedToApprove =
            $deptCheck->get_result()->num_rows > 0;

        $deptCheck->close();
    }
}

$request['can_approve'] = $isAllowedToApprove;

// ====================================================
// CHECK EDIT PERMISSIONS
// ====================================================
$canEdit = false;

if ($request['status'] === 'Pending') {

    if (in_array($role, ['admin', 'executive', 'hr'], true)) {
        $canEdit = true;
    } elseif (in_array($role, ['supervisor', 'manager-supervisor'], true)) {

        $deptCheck = $conn->prepare("
            SELECT 1
            FROM user_departments ud_requester
            INNER JOIN user_departments ud_editor
                ON ud_requester.department_id = ud_editor.department_id
            WHERE ud_requester.user_id = ?
              AND ud_editor.user_id = ?
            LIMIT 1
        ");

        $requesterId = (int)$request['requester_id'];
        $editorId = (int)$user_id;

        $deptCheck->bind_param("ii", $requesterId, $editorId);
        $deptCheck->execute();

        $canEdit = $deptCheck->get_result()->num_rows > 0;

        $deptCheck->close();
    } elseif ($role === 'user') {
        $canEdit = (int)$user_id === (int)$request['requester_id'];
    }
}

$request['can_edit'] = $canEdit;

// ====================================================
//  FINAL CLEAN JSON OUTPUT
// ====================================================
echo json_encode($request);

$stmt->close();
$conn->close();
