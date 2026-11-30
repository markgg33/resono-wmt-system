<?php

session_start();

require 'connection_db.php';

require_once __DIR__ .
    '/ot-requests/ot_validation_helpers.php';

header('Content-Type: application/json');


// =====================================================
// REQUEST METHOD
// =====================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    echo json_encode([
        "status" => "error",
        "message" => "Invalid request method."
    ]);

    exit;
}


// =====================================================
// SESSION / REQUEST DATA
// =====================================================

$requester_id =
    (int)($_SESSION['user_id'] ?? 0);

$requester_role =
    strtolower(
        trim($_SESSION['role'] ?? 'user')
    );

$request_for =
    strtolower(
        trim($_POST['request_for'] ?? 'self')
    );

if (
    $request_for !== 'self' &&
    $request_for !== 'other'
) {
    $request_for = 'self';
}

$target_user_id =
    (int)($_POST['target_user_id'] ?? 0);

$tracker_date =
    $_POST['tracker_date'] ?? '';

$hours =
    $_POST['hours'] ?? '';

$reason =
    trim($_POST['reason'] ?? '');

$recipient_id =
    (int)($_POST['recipient_id'] ?? 0);


// =====================================================
// BASIC VALIDATION
// =====================================================

if (
    !$requester_id ||
    !$target_user_id ||
    !$tracker_date ||
    !$hours ||
    !$reason ||
    !$recipient_id
) {

    echo json_encode([
        "status" => "error",
        "message" => "Missing required fields."
    ]);

    exit;
}


// =====================================================
// NORMALIZE DATE
// =====================================================

$normalizedDate =
    date(
        'Y-m-d',
        strtotime($tracker_date)
    );

if (
    !$normalizedDate ||
    $normalizedDate === '1970-01-01'
) {

    echo json_encode([
        "status" => "error",
        "message" => "Invalid tracker date."
    ]);

    exit;
}

$tracker_date =
    $normalizedDate;


// =====================================================
// NORMALIZE HH:MM → HH:MM:SS
// =====================================================

if (
    preg_match(
        '/^(\d{1,2}):([0-5][0-9])$/',
        trim($hours),
        $matches
    )
) {

    $inputHours =
        (int)$matches[1];

    $inputMinutes =
        (int)$matches[2];

    if ($inputHours > 23) {

        echo json_encode([
            "status" => "error",
            "message" =>
            "Hours cannot exceed 23."
        ]);

        exit;
    }

    $hours =
        sprintf(
            '%02d:%02d:00',
            $inputHours,
            $inputMinutes
        );
} else {

    echo json_encode([
        "status" => "error",
        "message" =>
        "Invalid hours format. Use HH:MM."
    ]);

    exit;
}


// =====================================================
// ROLE CONFIGURATION
// =====================================================

$higherRoles = [
    'admin',
    'hr',
    'executive'
];


// =====================================================
// LOAD REQUESTER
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
    $requester_id
);

$stmt->execute();

$requester =
    $stmt
    ->get_result()
    ->fetch_assoc();

$stmt->close();

if (!$requester) {

    echo json_encode([
        "status" => "error",
        "message" => "Requester account not found."
    ]);

    exit;
}

$requester_role =
    strtolower(
        trim($requester['role'])
    );


// =====================================================
// LOAD TARGET EMPLOYEE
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
    $target_user_id
);

$stmt->execute();

$target =
    $stmt
    ->get_result()
    ->fetch_assoc();

$stmt->close();

if (!$target) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "Selected employee was not found."
    ]);

    exit;
}

$target_role =
    strtolower(
        trim($target['role'])
    );



// =====================================================
// 1️⃣ VALIDATE REQUESTER → TARGET
// =====================================================

$targetAllowed = false;

// ---------------------------------------------
// SELF
// ---------------------------------------------

if ($target_user_id === $requester_id) {

    $targetAllowed = true;
}

// ---------------------------------------------
// HIGHER ROLES
// ---------------------------------------------

elseif (
    in_array(
        $requester_role,
        $higherRoles,
        true
    )
) {

    $targetAllowed =
        strtolower(trim($target['status'])) === 'active';
}

// ---------------------------------------------
// SUPERVISOR / MANAGER-SUPERVISOR
// ---------------------------------------------

elseif (
    in_array(
        $requester_role,
        ['supervisor', 'manager-supervisor'],
        true
    )
) {

    if (
        strtolower(trim($target['status'])) === 'active'
    ) {

        $deptStmt = $conn->prepare("
            SELECT 1
            FROM user_departments requester_dept
            INNER JOIN user_departments target_dept
                ON target_dept.department_id =
                   requester_dept.department_id
            WHERE requester_dept.user_id = ?
              AND target_dept.user_id = ?
            LIMIT 1
        ");

        $deptStmt->bind_param(
            "ii",
            $requester_id,
            $target_user_id
        );

        $deptStmt->execute();
        $deptStmt->store_result();

        $targetAllowed = ($deptStmt->num_rows > 0);

        $deptStmt->close();
    }
}

// ---------------------------------------------
// OTHER ROLES
// ---------------------------------------------

else {

    $targetAllowed = false;
}

if (!$targetAllowed) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "You are not authorized to create an overtime request for this employee."
    ]);

    exit;
}

// =====================================================
// 2️⃣ VALIDATE RECIPIENT
// =====================================================
//
// FOR MYSELF
//
// Target = regular user
//     → Supervisor + Admin + HR + Executive
//
// Target = Supervisor / Higher
//     → Admin + HR + Executive
//
// FOR ANOTHER EMPLOYEE
//
// Regardless of target employee role:
//     → Admin + HR + Executive ONLY
//
// Supervisor can NEVER be the recipient when
// filing an OT for another employee.
// =====================================================

$recipientAllowed = false;


// =====================================================
// FOR ANOTHER EMPLOYEE
// =====================================================

if ($request_for === 'other') {

    $recipientStmt = $conn->prepare("
        SELECT 1
        FROM users
        WHERE id = ?
          AND role IN (
              'admin',
              'hr',
              'executive',
              'manager-supervisor'
          )
          AND status = 'active'
        LIMIT 1
    ");

    $recipientStmt->bind_param(
        "i",
        $recipient_id
    );

    $recipientStmt->execute();

    $recipientStmt->store_result();

    $recipientAllowed =
        $recipientStmt->num_rows > 0;

    $recipientStmt->close();
}


// =====================================================
// FOR MYSELF
// =====================================================

else {

    // ---------------------------------------------
    // TARGET = REGULAR USER
    //
    // Self OT by regular user:
    // Supervisor + Admin + HR + Executive + Manager-Supervisor
    // ---------------------------------------------

    if (
        $target_role === 'user'
    ) {

        $recipientStmt = $conn->prepare("
            SELECT 1
            FROM users
            WHERE id = ?
              AND role IN (
                  'supervisor',
                  'admin',
                  'hr',
                  'executive',
                  'manager-supervisor'
              )
              AND status = 'active'
            LIMIT 1
        ");

        $recipientStmt->bind_param(
            "i",
            $recipient_id
        );

        $recipientStmt->execute();

        $recipientStmt->store_result();

        $recipientAllowed =
            $recipientStmt->num_rows > 0;

        $recipientStmt->close();
    }


    // ---------------------------------------------
    // TARGET = SUPERVISOR / HIGHER
    //
    // Self OT:
    // Admin + HR + Executive
    // ---------------------------------------------


    elseif (
        $target_role === 'supervisor' ||
        $target_role === 'manager-supervisor' ||
        in_array(
            $target_role,
            $higherRoles,
            true
        )
    ) {

        $allowedRecipientRoles = [
            'admin',
            'hr',
            'executive'
        ];

        // A supervisor filing OT for themselves
        // may also select a manager-supervisor.
        if (
            $target_role === 'supervisor' &&
            $requester_role === 'supervisor' &&
            $target_user_id === $requester_id
        ) {
            $allowedRecipientRoles[] = 'manager-supervisor';
        }

        $rolePlaceholders = implode(
            ',',
            array_fill(
                0,
                count($allowedRecipientRoles),
                '?'
            )
        );

        $recipientSql = "
        SELECT 1
        FROM users
        WHERE id = ?
          AND role IN ($rolePlaceholders)
          AND status = 'active'
        LIMIT 1
    ";

        $recipientStmt = $conn->prepare($recipientSql);

        $params = array_merge(
            [$recipient_id],
            $allowedRecipientRoles
        );

        $types = 'i' . str_repeat(
            's',
            count($allowedRecipientRoles)
        );

        $recipientStmt->bind_param(
            $types,
            ...$params
        );

        $recipientStmt->execute();

        $recipientStmt->store_result();

        $recipientAllowed =
            $recipientStmt->num_rows > 0;

        $recipientStmt->close();
    }
}

if (!$recipientAllowed) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "The selected recipient is not authorized to approve this overtime request."
    ]);

    exit;
}

// =====================================================
// 3️⃣ CHECK IF TARGET USER HAS A SHIFT
// =====================================================


$shiftStmt = $conn->prepare("
    SELECT 1
    FROM task_logs
    WHERE user_id = ?
      AND work_date = ?
    LIMIT 1
");

$shiftStmt->bind_param(
    "is",
    $target_user_id,
    $tracker_date
);

$shiftStmt->execute();

$shiftStmt->store_result();

if ($shiftStmt->num_rows === 0) {

    $shiftStmt->close();

    echo json_encode([
        "status" => "error",
        "message" =>
        "The selected employee cannot file overtime without a shift on the selected date."
    ]);

    exit;
}

$shiftStmt->close();


// =====================================================
// 3️⃣ CHECK IF TARGET USER HAS A VALID SHIFT
// =====================================================

/*
$shiftStmt = $conn->prepare("
    SELECT 1
    FROM scheduler_days
    WHERE user_id = ?
      AND work_date = ?
      AND schedule_code IN (
          'W',
          'RH',
          'SH',
          'CBRH',
          'CBSH'
      )

    UNION ALL

    SELECT 1
    FROM task_logs
    WHERE user_id = ?
      AND work_date = ?

    UNION ALL

    SELECT 1
    FROM task_logs_archive
    WHERE user_id = ?
      AND work_date = ?

    LIMIT 1
");

$shiftStmt->bind_param(
    "isisis",
    $target_user_id,
    $tracker_date,
    $target_user_id,
    $tracker_date,
    $target_user_id,
    $tracker_date
);

$shiftStmt->execute();
$shiftStmt->store_result();

if ($shiftStmt->num_rows === 0) {
    $shiftStmt->close();

    echo json_encode([
        "status" => "error",
        "message" =>
        "The selected employee cannot file overtime without a valid shift on the selected date."
    ]);

    exit;
}

$shiftStmt->close();

*/

// =====================================================
// 4️⃣ BLOCK OT IF TARGET HAS PENDING DTR AMENDMENTS
// =====================================================

$amendStmt = $conn->prepare("
    SELECT da.id
    FROM dtr_amendments da
    LEFT JOIN task_logs tl
        ON tl.id = da.log_id
    LEFT JOIN task_logs_archive tla
        ON tla.id = da.log_id
    WHERE da.user_id = ?
      AND da.status = 'Pending'
      AND (
            tl.work_date = ?
         OR tla.work_date = ?
      )
    LIMIT 1
");

$amendStmt->bind_param(
    "iss",
    $target_user_id,
    $tracker_date,
    $tracker_date
);

$amendStmt->execute();

$amendStmt->store_result();

if ($amendStmt->num_rows > 0) {

    $amendStmt->close();

    echo json_encode([
        "status" => "error",
        "message" =>
        "Submission Denied. Please wait until all amendments are approved or rejected before filing overtime."
    ]);

    exit;
}

$amendStmt->close();


// =====================================================
// 5️⃣ COMPUTE THEORETICAL PAID HOURS
// =====================================================

$paidSeconds =
    ot_compute_theoretical_paid_seconds(
        $conn,
        $target_user_id,
        $tracker_date
    );



// =====================================================
// 6️⃣ OT LIMIT RULES
//
// Rules:
// 1. First OT submission must be at least 15 minutes.
// 2. Subsequent submissions may be any duration.
// 3. Total Pending + Approved OT cannot exceed
//    the employee's daily OT capacity.
// 4. Rejected OT requests do not consume capacity.
// =====================================================

$requiredPaidSeconds = 8 * 3600;
$minOTSeconds = 15 * 60;


// -----------------------------------------------------
// CONVERT REQUESTED OT TO SECONDS
// -----------------------------------------------------

$parts = explode(':', $hours);

$reqH = (int)($parts[0] ?? 0);
$reqM = (int)($parts[1] ?? 0);
$reqS = (int)($parts[2] ?? 0);

$requestedOTSeconds =
    ($reqH * 3600) +
    ($reqM * 60) +
    $reqS;


// Reject zero or negative duration
if ($requestedOTSeconds <= 0) {

    echo json_encode([
        "status" => "error",
        "message" => "Overtime duration must be greater than zero."
    ]);

    exit;
}


// -----------------------------------------------------
// MUST HAVE AT LEAST 8 HOURS THEORETICAL PAID HOURS
// -----------------------------------------------------

if ($paidSeconds < $requiredPaidSeconds) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "The selected employee cannot file overtime unless theoretical paid hours reach at least 8:00."
    ]);

    exit;
}


// -----------------------------------------------------
// COMPUTE DAILY OT CAPACITY
// -----------------------------------------------------

$maxOTSeconds =
    $paidSeconds - $requiredPaidSeconds;


// -----------------------------------------------------
// GET ALREADY COMMITTED OT
//
// Pending + Approved consume capacity.
// Rejected requests are excluded by the helper.
// -----------------------------------------------------

$alreadyCommittedSeconds =
    ot_sum_committed_ot_seconds(
        $conn,
        $target_user_id,
        $tracker_date,
        null
    );


// -----------------------------------------------------
// COMPUTE REMAINING OT CAPACITY
// -----------------------------------------------------

$remainingOTSeconds = max(
    0,
    $maxOTSeconds - $alreadyCommittedSeconds
);


// -----------------------------------------------------
// CHECK WHETHER THIS IS THE FIRST OT SUBMISSION
//
// Only Pending and Approved requests count.
// Rejected requests do not count.
// -----------------------------------------------------

$existingOTStmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM ot_requests
    WHERE user_id = ?
      AND tracker_date = ?
      AND status IN ('pending', 'approved')
");

$existingOTStmt->bind_param(
    "is",
    $target_user_id,
    $tracker_date
);

$existingOTStmt->execute();

$existingOTCount = (int)(
    $existingOTStmt
        ->get_result()
        ->fetch_assoc()['total'] ?? 0
);

$existingOTStmt->close();

$isFirstSubmission = ($existingOTCount === 0);


// -----------------------------------------------------
// CHECK 1: NO REMAINING OT CAPACITY
// -----------------------------------------------------

if ($remainingOTSeconds <= 0) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "No overtime capacity remains for this date."
    ]);

    exit;
}


// -----------------------------------------------------
// CHECK 2: FIRST SUBMISSION MINIMUM OF 15 MINUTES
//
// This minimum applies ONLY to the first submission.
// Subsequent submissions may be shorter than 15 minutes.
// -----------------------------------------------------

if (
    $isFirstSubmission &&
    $requestedOTSeconds < $minOTSeconds
) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "Your first overtime request for this date must be at least 15 minutes."
    ]);

    exit;
}


// -----------------------------------------------------
// CHECK 3: REQUEST MUST NOT EXCEED REMAINING CAPACITY
//
// Applies to both first and subsequent submissions.
// -----------------------------------------------------

if ($requestedOTSeconds > $remainingOTSeconds) {

    $remH = floor($remainingOTSeconds / 3600);
    $remM = floor(($remainingOTSeconds % 3600) / 60);

    $capH = floor($maxOTSeconds / 3600);
    $capM = floor(($maxOTSeconds % 3600) / 60);

    $usedH = floor($alreadyCommittedSeconds / 3600);
    $usedM = floor(($alreadyCommittedSeconds % 3600) / 60);

    echo json_encode([
        "status" => "error",
        "message" =>
        "You can only file up to " .
            sprintf("%d:%02d", $remH, $remM) .
            " more overtime for this date (" .
            sprintf("%d:%02d", $usedH, $usedM) .
            " already pending or approved; daily OT cap " .
            sprintf("%d:%02d", $capH, $capM) .
            " above 8:00)."
    ]);

    exit;
}


// =====================================================
// 7️⃣ PREVENT DUPLICATE PENDING OT
// =====================================================

$dupStmt = $conn->prepare("
    SELECT id, hours
    FROM ot_requests
    WHERE user_id = ?
      AND tracker_date = ?
      AND status = 'pending'
");

$dupStmt->bind_param(
    "is",
    $target_user_id,
    $tracker_date
);

$dupStmt->execute();

$dupResult = $dupStmt->get_result();

$pendingRequests = [];

while ($pendingRow = $dupResult->fetch_assoc()) {
    $pendingRequests[] = $pendingRow;
}

$dupStmt->close();


// =====================================================
// 8️⃣ INSERT OT REQUEST
//
// user_id      = EMPLOYEE OT IS FOR
// requested_by = PERSON WHO FILED THE REQUEST
// recipient_id = APPROVER
// =====================================================

$stmt = $conn->prepare("
    INSERT INTO ot_requests
    (
        user_id,
        requested_by,
        tracker_date,
        hours,
        reason,
        recipient_id,
        status
    )
    VALUES
    (
        ?,
        ?,
        ?,
        ?,
        ?,
        ?,
        'pending'
    )
");

$stmt->bind_param(
    "iisssi",
    $target_user_id,
    $requester_id,
    $tracker_date,
    $hours,
    $reason,
    $recipient_id
);


if ($stmt->execute()) {

    echo json_encode([
        "status" => "success",
        "message" =>
        "Overtime request submitted successfully."
    ]);
} else {

    echo json_encode([
        "status" => "error",
        "message" =>
        "Failed to submit overtime request.",
        "debug" =>
        $stmt->error
    ]);
}

$stmt->close();

$conn->close();
