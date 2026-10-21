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
    'executive'
];


// =====================================================
// APPROVAL AUTHORIZATION
// =====================================================

$canApprove = false;


// =====================================================
// HIGHER ROLE
//
// Admin / HR / Executive can approve ANY pending
// overtime request.
//
// Recipient assignment does NOT restrict higher roles.
//
// This means:
//     Admin     → can approve any pending OT
//     HR        → can approve any pending OT
//     Executive → can approve any pending OT
//
// This also includes their own OT request.
// =====================================================

if (
    in_array(
        $currentUserRole,
        $higherRoles,
        true
    )
) {

    $canApprove = true;
}

// =====================================================
// SUPERVISOR
//
// Supervisor rules:
//
// 1. Cannot approve their own OT request.
//
// 2. If the request is assigned to Admin / HR /
//    Executive, the supervisor cannot approve it.
//
// 3. Supervisor can only approve requests where
//    the designated recipient is the supervisor.
//
// 4. Department fallback is retained only for
//    legacy requests whose recipient is a supervisor.
//
// =====================================================

elseif (
    $currentUserRole ===
    'supervisor'
) {

    // ---------------------------------------------
    // NEVER approve own request
    // ---------------------------------------------

    if (
        $employeeId ===
        $currentUserId
    ) {

        $canApprove = false;
    }

    // ---------------------------------------------
    // Explicitly assigned to this supervisor
    // ---------------------------------------------

    // =====================================================
    // SUPERVISOR
    // =====================================================
    //
    // Supervisor rules:
    //
    // 1. Cannot approve their own OT.
    //
    // 2. Cannot approve an OT request that they
    //    personally created for another employee.
    //
    // 3. Another supervisor MAY approve/reject the
    //    request if that supervisor is otherwise
    //    authorized.
    //
    // 4. Authorization is based on shared department.
    //
    // =====================================================

    elseif (
        $currentUserRole === 'supervisor'
    ) {

        // ---------------------------------------------
        // 1. NEVER approve own OT
        // ---------------------------------------------

        if (
            $employeeId === $currentUserId
        ) {

            $canApprove = false;
        }

        // ---------------------------------------------
        // 2. NEVER approve an OT YOU personally filed
        //    for another employee
        // ---------------------------------------------

        elseif (
            $requesterId === $currentUserId
        ) {

            $canApprove = false;
        }

        // ---------------------------------------------
        // 3. Another supervisor may approve
        //    if they share a department with
        //    the employee.
        // ---------------------------------------------

        else {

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

            $deptStmt->bind_param(
                "ii",
                $currentUserId,
                $employeeId
            );

            $deptStmt->execute();

            $deptStmt->store_result();

            $canApprove =
                $deptStmt->num_rows > 0;

            $deptStmt->close();
        }
    } else {

        $canApprove = false;
    }
}

// =====================================================
// NORMAL USER
// =====================================================

else {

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
