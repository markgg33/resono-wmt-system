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

        recipient.role AS recipient_role

    FROM ot_requests ot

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


// =====================================================
// HIGHER ROLES
// =====================================================

$higherRoles = [
    'admin',
    'hr',
    'executive'
];

$canReject = false;


// =====================================================
// HIGHER ROLE
//
// Admin / HR / Executive can reject ANY pending
// overtime request.
//
// Recipient assignment does NOT restrict higher roles.
//
// This means:
//     Admin     → can reject any pending OT
//     HR        → can reject any pending OT
//     Executive → can reject any pending OT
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

    $canReject = true;
}


// =====================================================
// SUPERVISOR
//
// Supervisor rules:
//
// 1. Cannot reject their own OT request.
//
// 2. If the request is assigned to Admin / HR /
//    Executive, the supervisor cannot reject it.
//
// 3. Supervisor can only reject requests where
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
    // NEVER reject own request
    // ---------------------------------------------

    if (
        $employeeId ===
        $currentUserId
    ) {

        $canReject = false;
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
    // 1. Cannot reject their own OT.
    //
    // 2. Cannot reject an OT request that they
    //    personally created for another employee.
    //
    // 3. Another supervisor MAY reject the request
    //    if that supervisor is otherwise authorized.
    //
    // 4. Authorization is based on shared department.
    //
    // =====================================================

    elseif (
        $currentUserRole === 'supervisor'
    ) {

        // ---------------------------------------------
        // 1. NEVER reject own OT
        // ---------------------------------------------

        if (
            $employeeId === $currentUserId
        ) {

            $canReject = false;
        }

        // ---------------------------------------------
        // 2. NEVER reject an OT YOU personally filed
        //    for another employee
        // ---------------------------------------------

        elseif (
            $requesterId === $currentUserId
        ) {

            $canReject = false;
        }

        // ---------------------------------------------
        // 3. Another supervisor may reject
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

            $canReject =
                $deptStmt->num_rows > 0;

            $deptStmt->close();
        }
    } else {

        $canReject = false;
    }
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
