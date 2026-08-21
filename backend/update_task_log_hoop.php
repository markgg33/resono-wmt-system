<?php

require 'connection_db.php';
session_start();

header('Content-Type: application/json');

$user_role = $_SESSION['role'] ?? '';
$canViewOthers = in_array(
    $user_role,
    ['admin', 'hr', 'executive', 'supervisor']
);

if (!isset($_SESSION['user_id'])) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized'
    ]);
    exit;
}

$current_user_id = intval($_SESSION['user_id']);

$data = json_decode(file_get_contents('php://input'), true);

$id = intval($data['id'] ?? 0);
$source = $data['source'] ?? '';
$hoop_eligible = intval($data['hoop_eligible'] ?? 0);

if (!$id) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid task log ID.'
    ]);
    exit;
}

if (!in_array($hoop_eligible, [0, 1], true)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid HOOP value.'
    ]);
    exit;
}

if (!in_array($source, ['active', 'archive'], true)) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid task source.'
    ]);
    exit;
}


/*
|--------------------------------------------------------------------------
| Determine table
|--------------------------------------------------------------------------
*/

$table = ($source === 'archive')
    ? 'task_logs_archive'
    : 'task_logs';


/*
|--------------------------------------------------------------------------
| Security
|--------------------------------------------------------------------------
|
| Admin/HR/Executive/Supervisor may update the selected user's task log.
| Normal users may only update their own task logs.
|
*/

if ($canViewOthers) {

    $sql = "
        UPDATE {$table}
        SET hoop_eligible = ?
        WHERE id = ?
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to prepare update.'
        ]);
        exit;
    }

    $stmt->bind_param(
        "ii",
        $hoop_eligible,
        $id
    );
} else {

    $sql = "
        UPDATE {$table}
        SET hoop_eligible = ?
        WHERE id = ?
          AND user_id = ?
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Failed to prepare update.'
        ]);
        exit;
    }

    $stmt->bind_param(
        "iii",
        $hoop_eligible,
        $id,
        $current_user_id
    );
}


if (!$stmt->execute()) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Failed to update HOOP status: ' . $stmt->error
    ]);

    $stmt->close();
    $conn->close();
    exit;
}


if ($stmt->affected_rows === 0) {

    /*
     * affected_rows can be 0 when the value is already the
     * requested value, so this is not necessarily an error.
     */

    echo json_encode([
        'status' => 'success',
        'message' => 'HOOP status unchanged.',
        'hoop_eligible' => $hoop_eligible
    ]);
} else {

    echo json_encode([
        'status' => 'success',
        'message' => 'HOOP status updated.',
        'hoop_eligible' => $hoop_eligible
    ]);
}

$stmt->close();
$conn->close();
