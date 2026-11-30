<?php

session_start();

require_once __DIR__ . '/../connection_db.php';

header('Content-Type: application/json');


// =====================================================
// REQUEST METHOD
// =====================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid request method.'
    ]);

    exit;
}


// =====================================================
// CURRENT USER
// =====================================================

$currentUserId =
    (int)($_SESSION['user_id'] ?? 0);

$currentUserRole =
    strtolower(
        trim($_SESSION['role'] ?? 'user')
    );

if (!$currentUserId) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized.'
    ]);

    exit;
}


// =====================================================
// INPUT
// =====================================================

$data =
    json_decode(
        file_get_contents('php://input'),
        true
    );

$requestId =
    (int)($data['id'] ?? 0);

$remarks =
    trim($data['remarks'] ?? '');


if (!$requestId) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid OT request.'
    ]);

    exit;
}


// =====================================================
// LOAD REQUEST
// =====================================================


$stmt = $conn->prepare("
    SELECT
        ot.id,
        ot.user_id,
        ot.requested_by,
        ot.recipient_id,
        ot.status,
        employee.role AS employee_role,
        recipient.role AS recipient_role

    FROM ot_requests ot

    INNER JOIN users employee
        ON employee.id = ot.user_id

    LEFT JOIN users recipient
        ON recipient.id = ot.recipient_id

    WHERE ot.id = ?

    LIMIT 1
");


$stmt->bind_param(
    "i",
    $requestId
);

$stmt->execute();

$request =
    $stmt
    ->get_result()
    ->fetch_assoc();

$stmt->close();


if (!$request) {

    echo json_encode([
        'status' => 'error',
        'message' => 'OT request not found.'
    ]);

    exit;
}


if (
    strtolower($request['status']) !==
    'pending'
) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'This OT request has already been processed.'
    ]);

    exit;
}


$employeeId =
    (int)$request['user_id'];

$requesterId =
    (int)($request['requested_by'] ?? 0);

$recipientId =
    (int)$request['recipient_id'];


$employeeRole = strtolower(
    trim($request['employee_role'] ?? '')
);



// =====================================================
// HIGHER ROLES
// =====================================================

$higherRoles = [
    'admin',
    'hr',
    'executive',
    'manager-supervisor'
];


$canReject = false;

// =====================================================
// ADMIN / HR / EXECUTIVE
// Can reject any pending OT request.
// =====================================================

if (in_array($currentUserRole, $higherRoles, true)) {

    $canReject = true;
}

// =====================================================
// MANAGER-SUPERVISOR
// Must be the designated recipient.
// Cannot reject own OT or a request personally filed.
// =====================================================

elseif ($currentUserRole === 'manager-supervisor') {

    $canReject = (
        $employeeId !== $currentUserId &&
        $requesterId !== $currentUserId &&
        $recipientId === $currentUserId
    );
}

// =====================================================
// SUPERVISOR
// Can reject regular users' requests only when
// sharing a department with the employee.
// Cannot reject own OT or requests personally filed.
// =====================================================

elseif ($currentUserRole === 'supervisor') {

    if (
        $employeeRole === 'user' &&
        $employeeId !== $currentUserId &&
        $requesterId !== $currentUserId
    ) {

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
                $currentUserId,
                $employeeId
            );

            $deptStmt->execute();
            $deptStmt->store_result();

            $canReject = ($deptStmt->num_rows > 0);

            $deptStmt->close();
        }
    }
}

// =====================================================
// ALL OTHER ROLES
// =====================================================

else {

    $canReject = false;
}

if (!$canReject) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'You are not authorized to reject this overtime request.'
    ]);

    exit;
}


// =====================================================
// REJECT
// =====================================================

$stmt = $conn->prepare("
    UPDATE ot_requests
    SET
        status = 'rejected',
        checked_by = ?,
        remarks = ?,
        date_checked = NOW()
    WHERE id = ?
      AND status = 'pending'
");

$stmt->bind_param(
    "isi",
    $currentUserId,
    $remarks,
    $requestId
);


if ($stmt->execute()) {

    if ($stmt->affected_rows > 0) {

        echo json_encode([
            'status' => 'success',
            'message' =>
            'OT request rejected successfully.'
        ]);
    } else {

        echo json_encode([
            'status' => 'error',
            'message' =>
            'The OT request could not be rejected. It may have already been processed.'
        ]);
    }
} else {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Failed to reject OT request.'
    ]);
}

$stmt->close();

$conn->close();
