<?php
// ============================================
// get_scheduler_matrix.php
// Returns users + scheduler_days for a date range with ABSENT support
// ============================================
/*session_start();
require_once "../connection_db.php";
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    echo json_encode(["success" => false, "message" => "Unauthorized."]);
    exit;
}

$role = $_SESSION['role'];
$userId = $_SESSION['user_id'];
$departmentId = $_GET['department_id'] ?? '';
$employeeId   = $_GET['employee_id'] ?? '';
$month = $_GET['month'] ?? '';
$start = $_GET['start'] ?? '';
$end = $_GET['end'] ?? '';*/

session_start();

require_once "../connection_db.php";

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Unauthorized: Missing session.",
        "debug" => [
            "has_user_id" => isset($_SESSION['user_id']),
            "has_role" => isset($_SESSION['role'])
        ]
    ]);
    exit;
}

// Normalize session values.
$role = strtolower(trim((string) $_SESSION['role']));
$userId = (int) $_SESSION['user_id'];

// Authorized scheduler roles.
$authorizedRoles = [
    'admin',
    'executive',
    'hr',
    'supervisor',
    'manager-supervisor'
];

if (!in_array($role, $authorizedRoles, true)) {
    http_response_code(403);

    echo json_encode([
        "success" => false,
        "message" => "Unauthorized: Role does not have scheduler access.",
        "debug" => [
            "session_role" => $_SESSION['role'],
            "normalized_role" => $role
        ]
    ]);
    exit;
}

$departmentId = $_GET['department_id'] ?? '';
$employeeId = $_GET['employee_id'] ?? '';
$month = $_GET['month'] ?? '';
$start = $_GET['start'] ?? '';
$end = $_GET['end'] ?? '';

function is_valid_date($d)
{
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    return $dt && $dt->format('Y-m-d') === $d;
}

function parse_month_to_range($month)
{
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) return null;
    $y = (int)substr($month, 0, 4);
    $m = (int)substr($month, 5, 2);
    if ($m < 1 || $m > 12) return null;

    $start = sprintf("%04d-%02d-01", $y, $m);
    $end = date("Y-m-t", strtotime($start));
    return [$start, $end];
}

// Resolve date range
if ($month) {
    $range = parse_month_to_range($month);
    if (!$range) {
        echo json_encode(["success" => false, "message" => "Invalid month format (YYYY-MM)."]);
        exit;
    }
    [$start, $end] = $range;
} else {
    if (!is_valid_date($start) || !is_valid_date($end)) {
        echo json_encode(["success" => false, "message" => "Provide ?month=YYYY-MM OR ?start=YYYY-MM-DD&end=YYYY-MM-DD"]);
        exit;
    }
}

// Determine allowed departments
/*$allowedDepartments = [];
if (in_array($role, ['admin', 'executive', 'hr'])) {
    $res = $conn->query("SELECT id FROM departments");
    while ($row = $res->fetch_assoc()) $allowedDepartments[] = (int)$row['id'];
} else if ($role === 'supervisor') {
    $stmt = $conn->prepare("SELECT department_id FROM user_departments WHERE user_id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) $allowedDepartments[] = (int)$row['department_id'];
    $stmt->close();
}*/

// --------------------------------------------
// Determine allowed departments
// --------------------------------------------

$allowedDepartments = [];

if (in_array($role, ['admin', 'executive', 'hr', 'manager-supervisor'], true)) {

    // Admin, Executive, HR: access all departments.
    $res = $conn->query("
        SELECT id
        FROM departments
    ");

    while ($row = $res->fetch_assoc()) {
        $allowedDepartments[] = (int)$row['id'];
    }
} elseif (in_array($role, ['supervisor', 'manager-supervisor'], true)) {

    // Supervisor and Manager-Supervisor:
    // Retrieve departments from BOTH assignment sources.
    $stmt = $conn->prepare("
        SELECT department_id
        FROM user_departments
        WHERE user_id = ?

        UNION

        SELECT department_id
        FROM users
        WHERE id = ?
          AND department_id IS NOT NULL
    ");

    $stmt->bind_param("ii", $userId, $userId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $departmentIdValue = (int)$row['department_id'];

        if ($departmentIdValue > 0) {
            $allowedDepartments[] = $departmentIdValue;
        }
    }

    $stmt->close();
}
// --------------------------------------------
// Fetch users
// --------------------------------------------
$userSql = "
SELECT 
    u.id,
    u.first_name,
    u.middle_name,
    u.last_name,
    u.email,
    u.role,
    u.employee_id,
    u.status,
    u.profile_image,
    COALESCE(d.id, d2.id) AS department_id,
    COALESCE(d.name, d2.name) AS department_name
FROM users u
LEFT JOIN user_departments ud ON u.id = ud.user_id
LEFT JOIN departments d ON ud.department_id = d.id
LEFT JOIN departments d2 ON u.department_id = d2.id
";

/*$whereParts = ["u.status = 'active'"];
$params = [];
$types = "";

// Restrict by allowed departments
if (!empty($allowedDepartments)) {
    $placeholders = implode(',', array_fill(0, count($allowedDepartments), '?'));
    $whereParts[] = "COALESCE(d.id, d2.id) IN ($placeholders)";
    $types .= str_repeat("i", count($allowedDepartments));
    $params = array_merge($params, $allowedDepartments);
}

// Optional department filter
if ($departmentId !== "" && is_numeric($departmentId)) {
    if (!in_array((int)$departmentId, $allowedDepartments)) {
        echo json_encode(["success" => false, "message" => "Unauthorized department"]);
        exit;
    }
    $whereParts[] = "COALESCE(d.id, d2.id) = ?";
    $types .= "i";
    $params[] = (int)$departmentId;
}

if (!empty($whereParts)) $userSql .= " WHERE " . implode(" AND ", $whereParts);
$userSql .= " ORDER BY u.first_name ASC, u.last_name ASC";*/

$whereParts = ["u.status = 'active'"];
$params = [];
$types = "";

// Only authorized roles may access the scheduler.
/*
if (!in_array($role, ['admin', 'executive', 'hr', 'supervisor', 'manager-supervisor'], true)) {
    echo json_encode([
        "success" => false,
        "message" => "Unauthorized."
    ]);
    exit;
}*/



// Restrict supervisors to their assigned departments.
// This also supports the legacy users.department_id field.
if ($role === 'supervisor' || $role === 'manager-supervisor') {
    if (empty($allowedDepartments)) {
        $whereParts[] = "1 = 0";
    } else {
        $placeholders = implode(
            ',',
            array_fill(0, count($allowedDepartments), '?')
        );

        $whereParts[] = "(
            EXISTS (
                SELECT 1
                FROM user_departments access_ud
                WHERE access_ud.user_id = u.id
                  AND access_ud.department_id IN ($placeholders)
            )
            OR u.department_id IN ($placeholders)
        )";

        $types .= str_repeat("i", count($allowedDepartments) * 2);

        $params = array_merge(
            $params,
            $allowedDepartments,
            $allowedDepartments
        );
    }
}

// Optional department filter.
// EXISTS ensures secondary department assignments are recognized.
if ($departmentId !== '') {
    if (!ctype_digit((string)$departmentId) || (int)$departmentId < 1) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid department."
        ]);
        exit;
    }

    $departmentId = (int)$departmentId;

    if (!in_array($departmentId, $allowedDepartments, true)) {
        echo json_encode([
            "success" => false,
            "message" => "Unauthorized department."
        ]);
        exit;
    }

    $whereParts[] = "(
        EXISTS (
            SELECT 1
            FROM user_departments filter_ud
            WHERE filter_ud.user_id = u.id
              AND filter_ud.department_id = ?
        )
        OR u.department_id = ?
    )";

    $types .= "ii";
    $params[] = $departmentId;
    $params[] = $departmentId;
}

// Optional employee filter.
if ($employeeId !== '') {
    if (!ctype_digit((string)$employeeId) || (int)$employeeId < 1) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid employee."
        ]);
        exit;
    }

    $whereParts[] = "u.id = ?";
    $types .= "i";
    $params[] = (int)$employeeId;
}

$userSql .= " WHERE " . implode(" AND ", $whereParts);
$userSql .= " ORDER BY u.first_name ASC, u.last_name ASC";

$userStmt = $conn->prepare($userSql);
if (!$userStmt) {
    echo json_encode(["success" => false, "message" => "Prepare failed: " . $conn->error]);
    exit;
}
if ($types) $userStmt->bind_param($types, ...$params);
$userStmt->execute();
$userRes = $userStmt->get_result();

$usersMap = [];
$userIds = [];

while ($row = $userRes->fetch_assoc()) {
    $id = (int)$row['id'];
    if (!isset($usersMap[$id])) {
        $usersMap[$id] = [
            "id" => $id,
            "first_name" => $row['first_name'],
            "middle_name" => $row['middle_name'],
            "last_name" => $row['last_name'],
            "employee_id" => $row['employee_id'],
            "role" => $row['role'],
            "status" => $row['status'],
            "profile_image" => $row['profile_image'],
            "departments" => []
        ];
        $userIds[] = $id;
    }

    if (!empty($row['department_id'])) {
        $deptId = (int)$row['department_id'];
        $already = false;
        foreach ($usersMap[$id]['departments'] as $d) if ((int)$d['id'] === $deptId) $already = true;
        if (!$already) $usersMap[$id]['departments'][] = ["id" => $deptId, "name" => $row['department_name']];
    }
}
$userStmt->close();

$users = array_values($usersMap);
if (count($userIds) === 0) {
    echo json_encode(["success" => true, "start" => $start, "end" => $end, "users" => [], "scheduler" => []]);
    exit;
}

// --------------------------------------------
// Fetch scheduler_days for users
// --------------------------------------------
$placeholders = implode(',', array_fill(0, count($userIds), '?'));
$schedSql = "
SELECT user_id, work_date, schedule_code, call_time
FROM scheduler_days
WHERE work_date BETWEEN ? AND ?
  AND user_id IN ($placeholders)
";
$schedTypes = "ss" . str_repeat("i", count($userIds));
$schedParams = array_merge([$start, $end], $userIds);
$schedStmt = $conn->prepare($schedSql);
if (!$schedStmt) {
    echo json_encode(["success" => false, "message" => "Prepare failed: " . $conn->error]);
    exit;
}
$schedStmt->bind_param($schedTypes, ...$schedParams);
$schedStmt->execute();
$schedRes = $schedStmt->get_result();

$scheduler = [];
while ($r = $schedRes->fetch_assoc()) {
    $key = $r['user_id'] . "|" . $r['work_date'];
    $scheduler[$key] = [
        "schedule_code" => $r['schedule_code'],
        "call_time" => $r['call_time']
    ];
}
$schedStmt->close();

// --------------------------------------------
// Fetch approved leaves
// --------------------------------------------
//$leaveUrl = "../scheduler/get_approved_leave_days.php?start=$start&end=$end";

// --------------------------------------------
// Fetch approved leaves
// --------------------------------------------

$leaveMap = [];

$leavePlaceholders = implode(',', array_fill(0, count($userIds), '?'));

$leaveSql = "
    SELECT
        lr.user_id,
        d.leave_date
    FROM leave_requests lr
    INNER JOIN leave_request_dates d
        ON d.leave_request_id = lr.id
    WHERE lr.user_id IN ($leavePlaceholders)
      AND lr.status = 'Approved'
      AND d.status = 'Approved'
      AND d.leave_date BETWEEN ? AND ?
";

$leaveStmt = $conn->prepare($leaveSql);

if (!$leaveStmt) {
    echo json_encode([
        "success" => false,
        "message" => "Leave query prepare failed: " . $conn->error
    ]);
    exit;
}

$leaveTypes = str_repeat("i", count($userIds)) . "ss";
$leaveParams = array_merge($userIds, [$start, $end]);

$leaveStmt->bind_param($leaveTypes, ...$leaveParams);
$leaveStmt->execute();

$leaveRes = $leaveStmt->get_result();

while ($row = $leaveRes->fetch_assoc()) {

    $key = $row['user_id'] . "|" . $row['leave_date'];

    $leaveMap[$key] = true;
}

$leaveStmt->close();

// --------------------------------------------
// Fetch task logs to check for ABSENT
// --------------------------------------------
$taskPlaceholders = implode(',', array_fill(0, count($userIds), '?'));
$taskSql = "
SELECT user_id, work_date
FROM (
    SELECT user_id, work_date FROM task_logs
    WHERE user_id IN ($taskPlaceholders) AND work_date BETWEEN ? AND ?
    UNION ALL
    SELECT user_id, work_date FROM task_logs_archive
    WHERE user_id IN ($taskPlaceholders) AND work_date BETWEEN ? AND ?
) t
GROUP BY user_id, work_date
";
$taskTypes = str_repeat("i", count($userIds)) . "ss" . str_repeat("i", count($userIds)) . "ss";
$taskParams = array_merge($userIds, [$start, $end], $userIds, [$start, $end]);
$taskStmt = $conn->prepare($taskSql);
$taskStmt->bind_param($taskTypes, ...$taskParams);
$taskStmt->execute();
$taskRes = $taskStmt->get_result();

$taskMap = [];
while ($row = $taskRes->fetch_assoc()) $taskMap[$row['user_id'] . '|' . $row['work_date']] = true;

// --------------------------------------------
// ABSENT logic: mark scheduled work with no leave and no task as ABSENT
// --------------------------------------------

// OBSOLETE VERSION OF ABSENT LOGIC 1ST
/*foreach ($scheduler as $key => &$entry) {

    $code = strtoupper(trim($entry['schedule_code'] ?? ''));

    // Only schedules that require attendance should be checked.
    // RH = Regular Holiday
    // SH = Special Holiday
    // Off = Rest Day
    if (!in_array($code, ['W', 'CB'], true)) {
        continue;
    }

    $onLeave = isset($leaveMap[$key]);
    $hasTask = isset($taskMap[$key]);

    // Parse work_date from key
    [$userIdPart, $datePart] = explode('|', $key);

    // Only mark ABSENT for dates before today
    if (
        !$onLeave &&
        !$hasTask &&
        strtotime($datePart) < strtotime(date('Y-m-d'))
    ) {
        $entry['schedule_code'] = 'ABSENT';
    }
}

unset($entry);*/

// WORKING VERSION OF ABSENT LOGIC WITH CALL TIME CHECK (CURRENT / ORIGINAL) 2ND

/*foreach ($scheduler as $key => &$entry) {

    $code = strtoupper(trim($entry['schedule_code'] ?? ''));
    $hasCallTime = !empty($entry['call_time']);

    // Only schedules with an assigned call time are evaluated.
    if (!$hasCallTime) {
        continue;
    }

    $onLeave = isset($leaveMap[$key]);
    $hasTask = isset($taskMap[$key]);

    [, $datePart] = explode('|', $key);

    // Only evaluate past dates.
    $isPastDate = strtotime($datePart) < strtotime(date('Y-m-d'));

    if (
        $isPastDate &&
        !$onLeave &&
        !$hasTask
    ) {
        $entry['schedule_code'] = 'ABSENT';
    }
}

unset($entry);*/

// LITERAL OPTIONAL CALL TIME FOR RH AND SH 3RD
/*
foreach ($scheduler as $key => &$entry) {

    $code = strtoupper(trim($entry['schedule_code'] ?? ''));

    // RH and SH are never automatically marked ABSENT,
    // regardless of whether they have a call time.
    if (in_array($code, ['RH', 'SH'], true)) {
        continue;
    }

    // Only schedules with an assigned call time are evaluated.
    $hasCallTime = !empty($entry['call_time']);

    if (!$hasCallTime) {
        continue;
    }

    $onLeave = isset($leaveMap[$key]);
    $hasTask = isset($taskMap[$key]);

    [, $datePart] = explode('|', $key);

    // Only evaluate past dates.
    $isPastDate = strtotime($datePart) < strtotime(date('Y-m-d'));

    if (
        $isPastDate &&
        !$onLeave &&
        !$hasTask
    ) {
        $entry['schedule_code'] = 'ABSENT';
    }
}

unset($entry);*/

// TEST FOR EACH 4TH
/*foreach ($scheduler as $key => &$entry) {

    $code = strtoupper(trim($entry['schedule_code'] ?? ''));

    // Only schedules that support call_time are evaluated.
    $codesWithCallTime = ['W', 'CB', 'CBRH', 'CBSH', 'RH', 'SH'];

    if (!in_array($code, $codesWithCallTime, true)) {
        continue;
    }

    // A schedule without call_time is not evaluated for ABSENT.
    // This preserves optional RH and SH.
    $hasCallTime = !empty($entry['call_time']);

    if (!$hasCallTime) {
        continue;
    }

    $onLeave = isset($leaveMap[$key]);
    $hasTask = isset($taskMap[$key]);

    [, $datePart] = explode('|', $key);

    // Only evaluate past dates.
    $isPastDate = strtotime($datePart) < strtotime(date('Y-m-d'));

    if (
        $isPastDate &&
        !$onLeave &&
        !$hasTask
    ) {
        $entry['schedule_code'] = 'ABSENT';
    }
}

unset($entry);*/

// --------------------------------------------
// ABSENT LOGIC 5th
// --------------------------------------------

foreach ($scheduler as $key => &$entry) {

    $code = strtoupper(trim($entry['schedule_code'] ?? ''));

    // Schedules that require an assigned call time for ABSENT detection.
    $codesWithCallTime = ['W', 'CB', 'CBRH', 'CBSH', 'RH', 'SH'];

    if (!in_array($code, $codesWithCallTime, true)) {
        continue;
    }

    // RH call time is optional.
    // Without an assigned call time, do not mark RH as absent.
    $hasCallTime = !empty($entry['call_time']);

    if (!$hasCallTime) {
        continue;
    }

    $onLeave = isset($leaveMap[$key]);
    $hasTask = isset($taskMap[$key]);

    [, $datePart] = explode('|', $key, 2);

    // Only evaluate completed days (before today).
    $isPastDate = strtotime($datePart) < strtotime(date('Y-m-d'));

    if (
        $isPastDate &&
        !$onLeave &&
        !$hasTask
    ) {

        // Use specific labels for holidays.
        if ($code === 'RH') {
            $entry['schedule_code'] = 'RH - Absent';
        } elseif ($code === 'SH') {
            $entry['schedule_code'] = 'SH - Absent';
        } else {
            $entry['schedule_code'] = 'ABSENT';
        }
    }
}

unset($entry);


$conn->close();

echo json_encode([
    "success" => true,
    "start" => $start,
    "end" => $end,
    "users" => $users,
    "scheduler" => $scheduler
]);
