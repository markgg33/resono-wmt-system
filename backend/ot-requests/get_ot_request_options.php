<?php

session_start();

require_once __DIR__ . '/../connection_db.php';

header('Content-Type: application/json');


// =====================================================
// AUTHENTICATION
// =====================================================

$requesterId = (int)($_SESSION['user_id'] ?? 0);
$requesterRole = strtolower(
    trim($_SESSION['role'] ?? 'user')
);

if (!$requesterId) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized.'
    ]);

    exit;
}


// =====================================================
// CONFIGURATION
// =====================================================

$higherRoles = [
    'admin',
    'hr',
    'executive'
];

$targetUserId =
    isset($_GET['target_user_id'])
    ? (int)$_GET['target_user_id']
    : 0;

$requestFor = strtolower(
    trim($_GET['request_for'] ?? 'self')
);

if (
    $requestFor !== 'self' &&
    $requestFor !== 'other'
) {
    $requestFor = 'self';
}


// =====================================================
// GET REQUESTER
// =====================================================

$stmt = $conn->prepare("
    SELECT
        id,
        role,
        status
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param(
    "i",
    $requesterId
);

$stmt->execute();

$requester =
    $stmt
    ->get_result()
    ->fetch_assoc();

$stmt->close();

if (!$requester) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Requester account not found.'
    ]);

    exit;
}


// =====================================================
// TARGET EMPLOYEES
//
// Only returned when no target_user_id is supplied.
//
// SELF is handled separately by the frontend.
// =====================================================

$targets = [];

if ($targetUserId === 0) {

    if ($requesterRole === 'supervisor') {

        // ---------------------------------------------
        // SUPERVISOR
        //
        // Only active users in the supervisor's
        // assigned departments.
        // ---------------------------------------------

        $stmt = $conn->prepare("
            SELECT DISTINCT
                u.id,
                u.first_name,
                u.middle_name,
                u.last_name,
                u.role
            FROM users u
            INNER JOIN user_departments ud
                ON ud.user_id = u.id
            INNER JOIN user_departments sud
                ON sud.department_id =
                   ud.department_id
               AND sud.user_id = ?
            WHERE u.status = 'active'
              AND u.id <> ?
            ORDER BY
                u.last_name,
                u.first_name
        ");

        $stmt->bind_param(
            "ii",
            $requesterId,
            $requesterId
        );
    } elseif (
        in_array(
            $requesterRole,
            $higherRoles,
            true
        ) ||
        $requesterRole === 'manager-supervisor'
    ) {

        // ---------------------------------------------
        // HIGHER ROLES
        //
        // No department restriction.
        // ---------------------------------------------

        $stmt = $conn->prepare("
            SELECT
                id,
                first_name,
                middle_name,
                last_name,
                role
            FROM users
            WHERE status = 'active'
              AND id <> ?
            ORDER BY
                last_name,
                first_name
        ");

        $stmt->bind_param(
            "i",
            $requesterId
        );
    } else {

        // ---------------------------------------------
        // NORMAL USER
        //
        // Cannot create OT for another employee.
        // ---------------------------------------------

        $targets = [];

        echo json_encode([
            'status' => 'success',
            'targets' => [],
            'recipients' => []
        ]);

        exit;
    }


    $stmt->execute();

    $result =
        $stmt->get_result();

    while ($row = $result->fetch_assoc()) {

        $targets[] = [
            'id' => (int)$row['id'],
            'first_name' =>
            $row['first_name'],
            'middle_name' =>
            $row['middle_name'],
            'last_name' =>
            $row['last_name'],
            'role' =>
            strtolower($row['role'])
        ];
    }

    $stmt->close();
}


// =====================================================
// INITIAL EMPLOYEE LIST REQUEST
//
// When request_for = other and no target_user_id
// is supplied, this request is ONLY asking for
// the list of employees that can be selected.
//
// Do NOT treat the requester as the target here.
// =====================================================

if (
    $requestFor === 'other' &&
    $targetUserId === 0
) {

    echo json_encode([
        'status' =>
        'success',

        'requester_id' =>
        $requesterId,

        'requester_role' =>
        $requesterRole,

        'request_for' =>
        $requestFor,

        'target_user_id' =>
        null,

        'target_role' =>
        null,

        'targets' =>
        $targets,

        'recipients' =>
        []
    ]);

    $conn->close();

    exit;
}


// =====================================================
// DETERMINE TARGET USER
//
// SELF:
//     requester
//
// OTHER:
//     selected employee
// =====================================================

$effectiveTargetId =
    $targetUserId > 0
    ? $targetUserId
    : $requesterId;

// =====================================================
// VALIDATE REQUEST TYPE
// =====================================================
//
// SELF:
//     Target must be the logged-in requester.
//
// OTHER:
//     Target must be another employee.
//
// =====================================================

if ($requestFor === 'self') {

    if ($effectiveTargetId !== $requesterId) {

        echo json_encode([
            'status' => 'error',
            'message' =>
            'Invalid self-request target.'
        ]);

        exit;
    }
} elseif ($requestFor === 'other') {

    if ($effectiveTargetId === $requesterId) {

        echo json_encode([
            'status' => 'error',
            'message' =>
            'For Another Employee requires a different employee.'
        ]);

        exit;
    }
}


// =====================================================
// VALIDATE TARGET ACCESS
// =====================================================

$targetStmt = $conn->prepare("
    SELECT
        id,
        role,
        status
    FROM users
    WHERE id = ?
    LIMIT 1
");

$targetStmt->bind_param(
    "i",
    $effectiveTargetId
);

$targetStmt->execute();

$target =
    $targetStmt
    ->get_result()
    ->fetch_assoc();

$targetStmt->close();

if (!$target) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Selected employee was not found.'
    ]);

    exit;
}


$targetRole =
    strtolower(
        trim($target['role'])
    );


// =====================================================
// TARGET PERMISSION
// =====================================================

$allowedTarget = false;


// ---------------------------------------------
// SELF
// ---------------------------------------------

if (
    $effectiveTargetId ===
    $requesterId
) {

    $allowedTarget = true;
}


// ---------------------------------------------
// HIGHER ROLE
// ---------------------------------------------

elseif (
    in_array(
        $requesterRole,
        $higherRoles,
        true
    ) ||
    $requesterRole === 'manager-supervisor'
) {

    // Higher roles can select any active user.
    $allowedTarget =
        strtolower($target['status']) ===
        'active';
}


// ---------------------------------------------
// SUPERVISOR
// ---------------------------------------------

elseif (
    $requesterRole === 'supervisor'
) {

    // Must be active.
    if (
        strtolower($target['status']) !==
        'active'
    ) {

        $allowedTarget = false;
    } else {

        // Must share at least one department.
        $deptStmt = $conn->prepare("
            SELECT 1
            FROM user_departments supervisor_dept
            INNER JOIN user_departments target_dept
                ON target_dept.department_id =
                   supervisor_dept.department_id
            WHERE supervisor_dept.user_id = ?
              AND target_dept.user_id = ?
            LIMIT 1
        ");

        $deptStmt->bind_param(
            "ii",
            $requesterId,
            $effectiveTargetId
        );

        $deptStmt->execute();

        $deptStmt->store_result();

        $allowedTarget =
            $deptStmt->num_rows > 0;

        $deptStmt->close();
    }
}


// ---------------------------------------------
// NORMAL USER
// ---------------------------------------------

else {

    $allowedTarget = false;
}


if (!$allowedTarget) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'You are not authorized to create an OT request for this employee.'
    ]);

    exit;
}

// =====================================================
// RECIPIENT RULE
//
// REGULAR USER REQUESTING FOR SELF:
//     Supervisor + Admin + HR + Executive
//
// SUPERVISOR REQUESTING FOR SELF:
//     Admin + HR + Executive + Manager-Supervisor
//
// MANAGER-SUPERVISOR REQUESTING FOR SELF:
//     Admin + HR + Executive
//
// OTHER AUTHORIZED ROLES REQUESTING FOR SELF:
//     Preserve existing behavior.
//
// REQUEST FOR ANOTHER EMPLOYEE:
//     Supervisor requester:
//         Admin + HR + Executive + Manager-Supervisor
//
//     Other authorized requesters:
//         Admin + HR + Executive
//
// Supervisor-to-supervisor approval is removed.
// =====================================================

$recipients = [];

$isSupervisorRequester =
    $requesterRole === 'supervisor';

$isManagerSupervisorRequester =
    $requesterRole === 'manager-supervisor';


// =====================================================
// FOR ANOTHER EMPLOYEE
// =====================================================

if ($requestFor === 'other') {

    if ($isSupervisorRequester) {

        // Supervisor cannot send an OT request
        // to another supervisor.
        $recipientStmt = $conn->prepare("
            SELECT
                id,
                first_name,
                middle_name,
                last_name,
                role
            FROM users
            WHERE role IN (
                'admin',
                'hr',
                'executive',
                'manager-supervisor'
            )
            AND status = 'active'
            ORDER BY
                last_name,
                first_name
        ");
    } else {

        // Preserve the existing recipient workflow
        // for all other authorized requesters.
        $recipientStmt = $conn->prepare("
            SELECT
                id,
                first_name,
                middle_name,
                last_name,
                role
            FROM users
            WHERE role IN (
                'admin',
                'hr',
                'executive',
                'manager-supervisor'
            )
            AND status = 'active'
            ORDER BY
                last_name,
                first_name
        ");
    }
}


// =====================================================
// FOR MYSELF: REGULAR USER
// =====================================================

elseif ($targetRole === 'user') {

    // Preserve the existing regular-user workflow.
    $recipientStmt = $conn->prepare("
        SELECT
            id,
            first_name,
            middle_name,
            last_name,
            role
        FROM users
        WHERE role IN (
            'admin',
            'hr',
            'executive',
            'supervisor',
            'manager-supervisor'
        )
        AND status = 'active'
        ORDER BY
            last_name,
            first_name
    ");
}


// =====================================================
// FOR MYSELF: SUPERVISOR
// =====================================================

elseif ($targetRole === 'supervisor') {

    if (
        $isSupervisorRequester &&
        $effectiveTargetId === $requesterId
    ) {

        // Supervisor's OT request must NOT be sent
        // to another supervisor.
        //
        // Manager-Supervisor is the replacement
        // approval option.
        $recipientStmt = $conn->prepare("
            SELECT
                id,
                first_name,
                middle_name,
                last_name,
                role
            FROM users
            WHERE role IN (
                'admin',
                'hr',
                'executive',
                'manager-supervisor'
            )
            AND status = 'active'
            ORDER BY
                last_name,
                first_name
        ");
    } else {

        // Preserve existing behavior for an authorized
        // higher-role requester targeting a supervisor.
        $recipientStmt = $conn->prepare("
            SELECT
                id,
                first_name,
                middle_name,
                last_name,
                role
            FROM users
            WHERE role IN (
                'admin',
                'hr',
                'executive'
            )
            AND status = 'active'
            ORDER BY
                last_name,
                first_name
        ");
    }
}


// =====================================================
// FOR MYSELF: MANAGER-SUPERVISOR
// =====================================================

elseif ($targetRole === 'manager-supervisor') {

    // Manager-Supervisor requesting for self:
    // Admin + HR + Executive.
    //
    // No supervisor-to-supervisor approval.
    $recipientStmt = $conn->prepare("
        SELECT
            id,
            first_name,
            middle_name,
            last_name,
            role
        FROM users
        WHERE role IN (
            'admin',
            'hr',
            'executive'
        )
        AND status = 'active'
        ORDER BY
            last_name,
            first_name
    ");
}


// =====================================================
// FOR MYSELF: ADMIN / HR / EXECUTIVE
// =====================================================

elseif (
    in_array(
        $targetRole,
        $higherRoles,
        true
    )
) {

    // Preserve the existing higher-role workflow.
    $recipientStmt = $conn->prepare("
        SELECT
            id,
            first_name,
            middle_name,
            last_name,
            role
        FROM users
        WHERE role IN (
            'admin',
            'hr',
            'executive'
        )
        AND status = 'active'
        ORDER BY
            last_name,
            first_name
    ");
} else {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Unable to determine the employee role.'
    ]);

    $conn->close();
    exit;
}


// =====================================================
// EXECUTE RECIPIENT QUERY
// =====================================================

$recipientStmt->execute();

$recipientResult = $recipientStmt->get_result();

while ($row = $recipientResult->fetch_assoc()) {

    $name = trim(
        implode(
            ' ',
            array_filter([
                $row['first_name'] ?? '',
                $row['middle_name'] ?? '',
                $row['last_name'] ?? ''
            ])
        )
    );

    if ($name === '') {
        $name = 'User #' . $row['id'];
    }

    $recipients[] = [
        'id' => (int)$row['id'],
        'name' => $name,
        'role' => strtolower($row['role'])
    ];
}

$recipientStmt->close();


// =====================================================
// RESPONSE
// =====================================================

echo json_encode([
    'status' => 'success',

    'requester_id' => $requesterId,

    'requester_role' => $requesterRole,

    'request_for' => $requestFor,

    'target_user_id' => $effectiveTargetId,

    'target_role' => $targetRole,

    'targets' => $targets,

    'recipients' => $recipients
]);

$conn->close();
