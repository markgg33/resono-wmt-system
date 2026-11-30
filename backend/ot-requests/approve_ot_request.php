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
// LOAD OT REQUEST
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


// =====================================================
// ONLY PENDING REQUESTS
// =====================================================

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

$employeeRole =
    strtolower(
        trim($request['employee_role'])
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




/* =====================================================
   APPROVAL AUTHORIZATION
===================================================== */

$canApprove = false;

/* =====================================================
   ADMIN / HR / EXECUTIVE

   These roles retain permission to approve any
   pending OT request.
===================================================== */

if (in_array($currentUserRole, $higherRoles, true)) {

    $canApprove = true;
}

/* =====================================================
   MANAGER-SUPERVISOR

   1. Cannot approve their own OT.
   2. Cannot approve an OT request they personally filed.
   3. Must be the designated recipient.
   4. May approve a supervisor's OT request when
      assigned as the recipient.
===================================================== */ elseif ($currentUserRole === 'manager-supervisor') {

    $canApprove = (
        $employeeId !== $currentUserId &&
        $requesterId !== $currentUserId &&
        $recipientId === $currentUserId
    );
}

/* =====================================================
   SUPERVISOR

   Supervisors may approve regular users' OT requests
   when they share a department.

   They CANNOT approve requests owned by:
   - Admin
   - HR
   - Executive
   - Another supervisor

   They also cannot approve their own OT or a request
   they personally filed for another employee.
===================================================== */ elseif ($currentUserRole === 'supervisor') {

    // Only allow supervisors to approve regular users' OT.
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

            $canApprove = ($deptStmt->num_rows > 0);

            $deptStmt->close();
        }
    }
}

/* =====================================================
   OTHER ROLES
===================================================== */ else {

    $canApprove = false;
}



// =====================================================
// DENY
// =====================================================

if (!$canApprove) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'You are not authorized to approve this overtime request.'
    ]);

    exit;
}


// =====================================================
// APPROVE
// =====================================================

$stmt = $conn->prepare("
    UPDATE ot_requests
    SET
        status = 'approved',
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
            'OT request approved successfully.'
        ]);
    } else {

        echo json_encode([
            'status' => 'error',
            'message' =>
            'The OT request could not be approved. It may have already been processed.'
        ]);
    }
} else {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Failed to approve OT request.'
    ]);
}

$stmt->close();

$conn->close();
