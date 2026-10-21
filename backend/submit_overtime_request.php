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

if (
    $target_user_id ===
    $requester_id
) {

    $targetAllowed = true;
}


// ---------------------------------------------
// HIGHER ROLE
// ---------------------------------------------

elseif (
    in_array(
        $requester_role,
        $higherRoles,
        true
    )
) {

    $targetAllowed =
        strtolower(
            $target['status']
        ) === 'active';
}


// ---------------------------------------------
// SUPERVISOR
// ---------------------------------------------

elseif (
    $requester_role ===
    'supervisor'
) {

    if (
        strtolower(
            $target['status']
        ) !== 'active'
    ) {

        $targetAllowed = false;
    } else {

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
            $requester_id,
            $target_user_id
        );

        $deptStmt->execute();

        $deptStmt->store_result();

        $targetAllowed =
            $deptStmt->num_rows > 0;

        $deptStmt->close();
    }
}


// ---------------------------------------------
// REGULAR USER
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
              'executive'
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
    // Supervisor + Admin + HR + Executive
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
                  'executive'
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
        in_array(
            $target_role,
            $higherRoles,
            true
        )
    ) {

        $recipientStmt = $conn->prepare("
            SELECT 1
            FROM users
            WHERE id = ?
              AND role IN (
                  'admin',
                  'hr',
                  'executive',
                  'supervisor'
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
// Expected payable base = 8:00
// Minimum OT = 0:15
// Maximum OT = theoretical paid excess
// =====================================================

$requiredPaidSeconds =
    8 * 3600;

$minOTSeconds =
    15 * 60;


// Convert requested OT
$parts =
    explode(':', $hours);

$reqH =
    (int)($parts[0] ?? 0);

$reqM =
    (int)($parts[1] ?? 0);

$reqS =
    (int)($parts[2] ?? 0);

$requestedOTSeconds =
    ($reqH * 3600) +
    ($reqM * 60) +
    $reqS;


// =====================================================
// MINIMUM OT
// =====================================================

/*if (
    $requestedOTSeconds <
    $minOTSeconds
) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "Minimum overtime duration is 15 minutes."
    ]);

    exit;
}*/


// =====================================================
// MUST HAVE 8 HOURS
// =====================================================

if (
    $paidSeconds <
    $requiredPaidSeconds
) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "The selected employee cannot file overtime unless theoretical paid hours reach at least 8:00."
    ]);

    exit;
}


// =====================================================
// MAX OT
// =====================================================

$maxOTSeconds =
    $paidSeconds -
    $requiredPaidSeconds;


$alreadyCommittedSeconds =
    ot_sum_committed_ot_seconds(
        $conn,
        $target_user_id,
        $tracker_date,
        null
    );


$remainingOTSeconds =
    max(
        0,
        $maxOTSeconds -
            $alreadyCommittedSeconds
    );


// =====================================================
// OT REQUEST VALIDATION
//
// Normal rule:
//     Minimum OT = 15 minutes
//
// Residual rule:
//     If the remaining OT capacity is LESS than
//     15 minutes, allow the employee to file the
//     exact remaining amount.
//
// Examples:
//
//     Remaining = 02:00
//     Request   = 00:15  -> ALLOW
//
//     Remaining = 00:10
//     Request   = 00:10  -> ALLOW
//
//     Remaining = 00:05
//     Request   = 00:05  -> ALLOW
//
//     Remaining = 00:05
//     Request   = 00:10  -> DENY
//
//     Remaining = 00:05
//     Request   = 00:15  -> DENY
//
// =====================================================


// -----------------------------------------------------
// NO REMAINING OT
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
// REQUEST EXCEEDS REMAINING OT
// -----------------------------------------------------

if (
    $requestedOTSeconds >
    $remainingOTSeconds
) {

    $remH =
        floor(
            $remainingOTSeconds / 3600
        );

    $remM =
        floor(
            (
                $remainingOTSeconds % 3600
            ) / 60
        );

    $capH =
        floor(
            $maxOTSeconds / 3600
        );

    $capM =
        floor(
            (
                $maxOTSeconds % 3600
            ) / 60
        );

    $usedH =
        floor(
            $alreadyCommittedSeconds / 3600
        );

    $usedM =
        floor(
            (
                $alreadyCommittedSeconds % 3600
            ) / 60
        );

    echo json_encode([
        "status" => "error",
        "message" =>
        "You can only file up to " .
            sprintf(
                "%d:%02d",
                $remH,
                $remM
            ) .
            " more overtime for this date (" .
            sprintf(
                "%d:%02d",
                $usedH,
                $usedM
            ) .
            " already pending or approved; daily OT cap " .
            sprintf(
                "%d:%02d",
                $capH,
                $capM
            ) .
            " above 8:00)."
    ]);

    exit;
}


// -----------------------------------------------------
// MINIMUM OT RULE
//
// NORMAL RULE:
//     Minimum OT = 15 minutes.
//
// RESIDUAL RULE:
//     A sub-15-minute OT request is allowed ONLY when:
//
//     1. There is already a previously filed OT request
//        for this employee/date.
//
//     2. That previous OT already consumes some of the
//        employee's available OT capacity.
//
//     3. The remaining OT capacity is less than 15 minutes.
//
//     4. The new request uses the ENTIRE remaining
//        residual amount.
//
// Examples:
//
//     Existing OT = 00:00
//     Remaining    = 00:09
//     Request      = 00:09
//     → DENY
//
//     Existing OT = 01:00
//     Remaining    = 00:09
//     Request      = 00:09
//     → ALLOW
//
//     Existing OT = 01:00
//     Remaining    = 00:09
//     Request      = 00:05
//     → DENY
//
//     Existing OT = 01:00
//     Remaining    = 00:09
//     Request      = 00:15
//     → DENY (exceeds remaining capacity)
//
//     Existing OT = 01:00
//     Remaining    = 00:20
//     Request      = 00:10
//     → DENY (normal minimum still applies)
//
// -----------------------------------------------------

$isResidualOT =
    $alreadyCommittedSeconds > 0 &&
    $remainingOTSeconds > 0 &&
    $remainingOTSeconds < $minOTSeconds;


// -----------------------------------------------------
// SUB-15-MINUTE REQUEST
// -----------------------------------------------------

if (
    $requestedOTSeconds < $minOTSeconds &&
    !$isResidualOT
) {

    echo json_encode([
        "status" => "error",
        "message" =>
        "Minimum overtime duration is 15 minutes."
    ]);

    exit;
}


// -----------------------------------------------------
// RESIDUAL OT
//
// If this is a genuine residual case, the employee
// must request the ENTIRE remaining amount.
// -----------------------------------------------------

if ($isResidualOT) {

    if (
        $requestedOTSeconds !==
        $remainingOTSeconds
    ) {

        $remH =
            floor(
                $remainingOTSeconds / 3600
            );

        $remM =
            floor(
                (
                    $remainingOTSeconds % 3600
                ) / 60
            );

        echo json_encode([
            "status" => "error",
            "message" =>
            "Only the remaining residual overtime of " .
                sprintf(
                    "%d:%02d",
                    $remH,
                    $remM
                ) .
                " may be requested."
        ]);

        exit;
    }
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
