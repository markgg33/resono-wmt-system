<?php
//WORKING VERSION
/*
session_start();
require '../connection_db.php';
header('Content-Type: application/json');

$id = $_GET['id'] ?? null;
$user_id = $_SESSION['user_id'] ?? null;

if (!$id || !$user_id) {
    echo json_encode(['status' => 'error', 'message' => 'Missing required parameters.']);
    exit;
}

// Fetch OT request
$stmt = $conn->prepare("
    SELECT 
    ot.*, 
    CONCAT(u.first_name, ' ', IFNULL(u.middle_name,''), ' ', u.last_name) AS employee_name,
    u.department_id AS request_department_id,
    ot.user_id AS request_owner_id
FROM ot_requests ot
JOIN users u ON ot.user_id = u.id
WHERE ot.id = ?

");
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();
$request = $result->fetch_assoc();
$stmt->close();


if (!$request) {
    echo json_encode(['status' => 'error', 'message' => 'OT request not found.']);
    exit;
}

// Fetch recipients (all users who can approve OT)
$recipients = [];
$roles = ['admin', 'hr', 'executive', 'supervisor'];
$rolePlaceholders = implode(',', array_fill(0, count($roles), '?'));
$types = str_repeat('s', count($roles));

$stmt = $conn->prepare("
    SELECT id, CONCAT(first_name, ' ', IFNULL(middle_name,''), ' ', last_name) AS full_name
    FROM users
    WHERE role IN ($rolePlaceholders)
");
$stmt->bind_param($types, ...$roles);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $recipients[] = [
        'id' => $row['id'],
        'name' => $row['full_name'] // return as 'name' for consistency with JS
    ];
}
$stmt->close();


// Get current user role
$stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();
$userRole = $res->fetch_assoc()['role'] ?? 'user';
$stmt->close();

echo json_encode([
    'status' => 'success',
    'request' => $request,
    'recipients' => $recipients,
    'user_role' => $userRole
]);
$conn->close();

*/

session_start();
require '../connection_db.php';
header('Content-Type: application/json');

$id = $_GET['id'] ?? null;
$user_id = $_SESSION['user_id'] ?? null;

if (!$id || !$user_id) {
    echo json_encode(['status' => 'error', 'message' => 'Missing required parameters.']);
    exit;
}

/* ------------------------------------------
   1. Fetch OT request + employee info
------------------------------------------- */
$stmt = $conn->prepare("
    SELECT 
        ot.*, 

        CONCAT(
            u.first_name,
            ' ',
            IFNULL(u.middle_name, ''),
            ' ',
            u.last_name
        ) AS employee_name,

        u.id AS employee_id,
        u.role AS employee_role,

        CONCAT(
            rb.first_name,
            ' ',
            IFNULL(rb.middle_name, ''),
            ' ',
            rb.last_name
        ) AS requester_name,

        rb.id AS requester_id,
        rb.role AS requester_role

    FROM ot_requests ot

    JOIN users u
        ON ot.user_id = u.id

    LEFT JOIN users rb
        ON ot.requested_by = rb.id

    WHERE ot.id = ?
");
$stmt->bind_param("i", $id);
$stmt->execute();
$result = $stmt->get_result();
$request = $result->fetch_assoc();
$stmt->close();

if (!$request) {
    echo json_encode(['status' => 'error', 'message' => 'OT request not found.']);
    exit;
}

$employeeId = $request['employee_id'];

/* ------------------------------------------
   2. Load all approver roles
------------------------------------------- */
/*
$recipients = [];
$roles = ['admin', 'hr', 'executive', 'supervisor', 'manager-supervisor'];
$rolePlaceholders = implode(',', array_fill(0, count($roles), '?'));
$types = str_repeat('s', count($roles));

$stmt = $conn->prepare("
    SELECT
        id,
        CONCAT(
            first_name,
            ' ',
            IFNULL(middle_name, ''),
            ' ',
            last_name
        ) AS full_name,
        role
    FROM users
    WHERE role IN ($rolePlaceholders)
");
$stmt->bind_param($types, ...$roles);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) {
    $recipients[] = [
        'id' => (int)$row['id'],
        'name' => $row['full_name'],
        'role' => strtolower($row['role'])
    ];
}
$stmt->close();*/

/* ------------------------------------------
   2. Load recipient list based on ORIGINAL
      REQUESTER ROLE
------------------------------------------- */

$recipients = [];

$requesterRole = strtolower(
    trim($request['requester_role'] ?? '')
);

// Determine permitted recipient roles.
switch ($requesterRole) {

    // USER: All five approver roles.
    case 'user':

        $roles = [
            'admin',
            'hr',
            'executive',
            'supervisor',
            'manager-supervisor'
        ];

        break;


    // ADMIN / HR / EXECUTIVE:
    // Maintain original restrictions.
    case 'admin':
    case 'hr':
    case 'executive':

        $roles = [
            'admin',
            'hr',
            'executive'
        ];

        break;


    // SUPERVISOR:
    // Cannot assign another supervisor.
    case 'supervisor':

        $roles = [
            'admin',
            'hr',
            'executive',
            'manager-supervisor'
        ];

        break;


    // MANAGER-SUPERVISOR.
    case 'manager-supervisor':

        $roles = [
            'admin',
            'hr',
            'executive',
            'manager-supervisor'
        ];

        break;


    default:

        // Fallback for older requests without requested_by
        // or without a recognized requester role. (Added manager-supervisor for users who requested from a new role)
        $roles = [
            'admin',
            'hr',
            'executive',
            'supervisor',
            'manager-supervisor'
        ];

        break;
}


// Load ALL users matching the permitted roles.
// This preserves the original dropdown behavior.

$rolePlaceholders = implode(
    ',',
    array_fill(0, count($roles), '?')
);

$types = str_repeat('s', count($roles));

$sql = "
    SELECT
        id,
        CONCAT(
            first_name,
            ' ',
            IFNULL(middle_name, ''),
            ' ',
            last_name
        ) AS full_name,
        LOWER(TRIM(role)) AS role
    FROM users
    WHERE LOWER(TRIM(role)) IN ($rolePlaceholders)
    ORDER BY first_name, last_name
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    throw new Exception(
        'Recipient query preparation failed: ' . $conn->error
    );
}

$stmt->bind_param($types, ...$roles);
$stmt->execute();

$res = $stmt->get_result();

while ($row = $res->fetch_assoc()) {

    $recipients[] = [
        'id' => (int)$row['id'],
        'name' => $row['full_name'],
        'role' => $row['role']
    ];
}

$stmt->close();

/* ------------------------------------------
   3. Get current user's role
------------------------------------------- */
$stmt = $conn->prepare("SELECT role FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();
$userRole = strtolower(
    trim($res->fetch_assoc()['role'] ?? 'user')
);
$stmt->close();

/* ------------------------------------------
   4. Multi-department Authorization Logic
------------------------------------------- 

// Auto-approve access for highest roles
if (in_array($userRole, ['admin', 'hr', 'executive'])) {
    $hasAccess = true;
} elseif ($userRole === 'supervisor') {

    // 🔥 Supervisor multi-department logic
    // Load supervisor's departments
    $supervisorDepartments = [];
    $stmt = $conn->prepare("SELECT department_id FROM user_departments WHERE user_id = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $resSup = $stmt->get_result();
    while ($r = $resSup->fetch_assoc()) {
        $supervisorDepartments[] = (int)$r['department_id'];
    }
    $stmt->close();

    // Load employee's departments
    $employeeDepartments = [];
    $stmt = $conn->prepare("SELECT department_id FROM user_departments WHERE user_id = ?");
    $stmt->bind_param("i", $employeeId);
    $stmt->execute();
    $resEmp = $stmt->get_result();
    while ($r = $resEmp->fetch_assoc()) {
        $employeeDepartments[] = (int)$r['department_id'];
    }
    $stmt->close();

    // Check intersection & exclude own requests
    if ($user_id !== $employeeId && count(array_intersect($supervisorDepartments, $employeeDepartments)) > 0) {
        $hasAccess = true;
    } else {
        $hasAccess = false;
    }
} else {
    $hasAccess = false;
}*/


/* ------------------------------------------
   4. Role-Based Authorization Logic
------------------------------------------- */

$hasAccess = false;

$currentUserId = (int)$user_id;
$currentUserRole = strtolower(trim($userRole));

$requestOwnerId = (int)($request['employee_id'] ?? 0);
$requesterId = (int)($request['requester_id'] ?? 0);
$recipientId = (int)($request['recipient_id'] ?? 0);

// =====================================================
// ADMIN / HR / EXECUTIVE
//
// Can access any OT request, preserving existing rules.
// =====================================================

if (
    in_array(
        $currentUserRole,
        ['admin', 'hr', 'executive', 'manager-supervisor'],
        true
    )
) {

    //$hasAccess = true;

    // Do not allow the person who filed the request
    // to approve or reject that same request.
    $hasAccess = ($requesterId !== $currentUserId);
}

// =====================================================
// SUPERVISOR
//
// 1. Cannot approve their own OT.
// 2. Cannot approve an OT request they personally filed.
// 3. Must share at least one department with the employee.
//
// This matches approve_ot_request.php.
// =====================================================

/*
elseif ($currentUserRole === 'supervisor') {

    $employeeRole = strtolower(
        trim($request['employee_role'] ?? '')
    );

    // Supervisors can only access requests belonging
    // to regular users.
    if ($employeeRole === 'user') {

        // Own request: view permission should be handled
        // separately. Do not grant approval access.
        if ($requestOwnerId === $currentUserId) {

            $hasAccess = false;
        }

        // Request specifically assigned to this supervisor.
        elseif ($recipientId === $currentUserId) {

            $hasAccess = true;
        }

        // Otherwise, check department membership.
        else {

            $stmt = $conn->prepare("
                SELECT 1
                FROM user_departments supervisor_dept
                INNER JOIN user_departments employee_dept
                    ON employee_dept.department_id =
                       supervisor_dept.department_id
                WHERE supervisor_dept.user_id = ?
                  AND employee_dept.user_id = ?
                LIMIT 1
            ");

            if ($stmt) {

                $stmt->bind_param(
                    "ii",
                    $currentUserId,
                    $requestOwnerId
                );

                $stmt->execute();
                $stmt->store_result();

                $hasAccess = ($stmt->num_rows > 0);

                $stmt->close();
            }
        }
    }
}*/ elseif ($currentUserRole === 'supervisor') {

    $employeeRole = strtolower(
        trim($request['employee_role'] ?? '')
    );

    $originalRequesterRole = strtolower(
        trim($request['requester_role'] ?? '')
    );

    // Supervisors can only approve requests for regular users.
    if ($employeeRole === 'user') {

        // RULE 1:
        // A supervisor cannot approve a request
        // personally submitted by themselves.
        if ($requesterId === $currentUserId) {

            $hasAccess = false;
        }

        // RULE 2:
        // A supervisor cannot approve requests
        // submitted by a Manager-Supervisor.
        elseif ($originalRequesterRole === 'manager-supervisor') {

            $hasAccess = false;
        }

        // RULE 3:
        // A supervisor cannot approve their own OT.
        elseif ($requestOwnerId === $currentUserId) {

            $hasAccess = false;
        }

        // RULE 4:
        // Request specifically assigned to this supervisor.
        elseif ($recipientId === $currentUserId) {

            $hasAccess = true;
        }

        // RULE 5:
        // Retain existing multi-department authorization.
        else {

            $stmt = $conn->prepare("
                SELECT 1
                FROM user_departments supervisor_dept
                INNER JOIN user_departments employee_dept
                    ON employee_dept.department_id =
                       supervisor_dept.department_id
                WHERE supervisor_dept.user_id = ?
                  AND employee_dept.user_id = ?
                LIMIT 1
            ");

            if ($stmt) {

                $stmt->bind_param(
                    "ii",
                    $currentUserId,
                    $requestOwnerId
                );

                $stmt->execute();
                $stmt->store_result();

                $hasAccess = ($stmt->num_rows > 0);

                $stmt->close();
            }
        }
    }
}



// =====================================================
// MANAGER-SUPERVISOR
//
// 1. Cannot approve their own OT.
// 2. Cannot approve an OT request they personally filed.
// 3. Must be the designated recipient.
//
// Department membership alone does not grant access.
// =====================================================


elseif ($currentUserRole === 'manager-supervisor') {

    // Manager-supervisor can approve only when:
    // 1. They are the designated recipient.
    // 2. They are not the employee receiving the OT.
    // 3. They did not personally file the request.
    // 4. The request is still pending.

    $requestStatus = strtolower(
        trim($request['status'] ?? '')
    );

    $hasAccess = (
        $requestOwnerId !== $currentUserId &&
        $requesterId !== $currentUserId &&
        $recipientId === $currentUserId &&
        $requestStatus === 'pending'
    );
}


// =====================================================
// ALL OTHER ROLES
// =====================================================

else {

    $hasAccess = false;
}


/* ------------------------------------------
   5. Return response
------------------------------------------- */
echo json_encode([
    'status' => 'success',
    'request' => $request,
    'recipients' => $recipients,
    'user_role' => $userRole,
    'has_access' => $hasAccess
]);

$conn->close();
