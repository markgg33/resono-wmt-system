<?php
//WORKING VERSION
/*
require "../connection_db.php";

$deptId = intval($_GET['dept'] ?? 0);
$year   = intval($_GET['year'] ?? date("Y"));
$month  = intval($_GET['month'] ?? date("n"));

if (!$deptId) {
    echo json_encode(["success" => false, "message" => "No department"]);
    exit;
}

// Get department name
$deptName = "";
$deptStmt = $conn->prepare("SELECT name FROM departments WHERE id = ?");
$deptStmt->bind_param("i", $deptId);
$deptStmt->execute();
$deptStmt->bind_result($deptName);
$deptStmt->fetch();
$deptStmt->close();

$sql = "
SELECT 
    td.description AS task_name,
    COUNT(*) AS task_count,
    ROUND(SUM(TIME_TO_SEC(t.total_duration)) / 3600, 2) AS total_hours
FROM (
    SELECT task_description_id, total_duration, date, user_id FROM task_logs
    UNION ALL
    SELECT task_description_id, total_duration, archived_month AS date, user_id FROM task_logs_archive
) t
INNER JOIN user_departments ud ON t.user_id = ud.user_id AND ud.is_primary = 1
LEFT JOIN task_descriptions td ON t.task_description_id = td.id
WHERE YEAR(t.date) = ? 
  AND MONTH(t.date) = ? 
  AND ud.department_id = ?
  AND td.work_mode_id <> 2  -- exclude Away-Time (non-billable)
GROUP BY td.description
ORDER BY total_hours DESC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("iii", $year, $month, $deptId);
$stmt->execute();
$result = $stmt->get_result();

$labels = [];
$values = [];
$list   = [];

while ($row = $result->fetch_assoc()) {
    $task_name = $row['task_name'] ?? "Unspecified";
    $total_hours = round($row['total_hours'], 2);

    $labels[] = $task_name;
    $values[] = $total_hours; // ✅ fixed: use total_hours instead of task_count
    $list[]   = [
        "task_name"   => $task_name,
        "task_count"  => intval($row['task_count']),
        "total_hours" => $total_hours
    ];
}

echo json_encode([
    "success"  => true,
    "deptName" => $deptName ?: "Unknown Department",
    "labels"   => $labels,
    "values"   => $values,
    "list"     => $list
]);


// TESTING (WORKING)
require "../connection_db.php";

$deptId = intval($_GET['dept'] ?? 0);
$year   = intval($_GET['year'] ?? date("Y"));
$month  = intval($_GET['month'] ?? date("n"));
$userId = intval($_GET['user_id'] ?? 0);

if (!$deptId) {
    echo json_encode(["success" => false, "message" => "No department"]);
    exit;
}

// Fetch department name
$deptName = "";
$deptStmt = $conn->prepare("SELECT name FROM departments WHERE id = ?");
$deptStmt->bind_param("i", $deptId);
$deptStmt->execute();
$deptStmt->bind_result($deptName);
$deptStmt->fetch();
$deptStmt->close();

$employeeName = "";

if ($userId > 0) {

    $empStmt = $conn->prepare("
        SELECT CONCAT(first_name,' ',last_name)
        FROM users
        WHERE id = ?
    ");

    $empStmt->bind_param("i", $userId);
    $empStmt->execute();
    $empStmt->bind_result($employeeName);
    $empStmt->fetch();
    $empStmt->close();
}

$sql = "
SELECT
    td.description AS task_name,
    COUNT(*) AS task_count,
    ROUND(SUM(TIME_TO_SEC(t.total_duration))/3600,2) AS total_hours

FROM (

    SELECT task_description_id,total_duration,date,user_id
    FROM task_logs

    UNION ALL

    SELECT task_description_id,total_duration,archived_month AS date,user_id
    FROM task_logs_archive

) t

INNER JOIN task_descriptions td
ON t.task_description_id = td.id

INNER JOIN department_work_modes dwm
ON dwm.work_mode_id = td.work_mode_id

WHERE YEAR(t.date)=?
AND MONTH(t.date)=?
AND dwm.department_id=?
AND td.work_mode_id<>2
";

if ($userId > 0) {

    $sql .= " AND t.user_id=? ";

}

$sql .= "
GROUP BY td.description
ORDER BY total_hours DESC
";

$stmt = $conn->prepare($sql);

if ($userId > 0) {

    $stmt->bind_param(
        "iiii",
        $year,
        $month,
        $deptId,
        $userId
    );
} else {

    $stmt->bind_param(
        "iii",
        $year,
        $month,
        $deptId
    );
}
$stmt->execute();
$result = $stmt->get_result();

$labels = [];
$values = [];
$list   = [];

while ($row = $result->fetch_assoc()) {
    $task_name = $row['task_name'] ?? "Unspecified";
    $total_hours = round($row['total_hours'], 2);

    $labels[] = $task_name;
    $values[] = $total_hours;
    $list[] = [
        "task_name"   => $task_name,
        "task_count"  => intval($row['task_count']),
        "total_hours" => $total_hours
    ];
}

echo json_encode([

    "success"       => true,

    "deptName"      => $deptName ?: "Unknown Department",

    "employeeName"  => $employeeName,

    "labels"        => $labels,

    "values"        => $values,

    "list"          => $list

]);
*/

// WITH INDIVIDUAL SUPPORT FOR DEPARTMENT AND EMPLOYEE FILTERS

require "../connection_db.php";

header("Content-Type: application/json");

// ======================================================
// DATE RANGE
// ======================================================

$startDate = $_GET['start_date'] ?? null;
$endDate   = $_GET['end_date'] ?? null;

if (!$startDate || !$endDate) {
    echo json_encode([
        "success" => false,
        "message" => "Missing date range"
    ]);
    exit;
}


// ======================================================
// DEPARTMENT FILTER
// ======================================================

$departmentIdsRaw = $_GET['department_ids'] ?? "";

$departmentIds = [];

if (!empty($departmentIdsRaw)) {

    $departmentIds = array_values(
        array_filter(
            array_unique(
                array_map(
                    'intval',
                    explode(',', $departmentIdsRaw)
                )
            ),
            fn($id) => $id > 0
        )
    );
}


// ======================================================
// EMPLOYEE FILTER
// ======================================================

$userIdsRaw = $_GET['user_ids'] ?? "";

$userIds = [];

if (!empty($userIdsRaw)) {

    $userIds = array_values(
        array_filter(
            array_unique(
                array_map(
                    'intval',
                    explode(',', $userIdsRaw)
                )
            ),
            fn($id) => $id > 0
        )
    );
}


// ======================================================
// MAIN QUERY
// ======================================================

$sql = "
SELECT
    td.description AS task_name,
    COUNT(*) AS task_count,
    ROUND(
        SUM(TIME_TO_SEC(t.total_duration)) / 3600,
        2
    ) AS total_hours

FROM (

    SELECT
        task_description_id,
        total_duration,
        work_date,
        user_id

    FROM task_logs

    UNION ALL

    SELECT
        task_description_id,
        total_duration,
        work_date,
        user_id

    FROM task_logs_archive

) t

INNER JOIN task_descriptions td
    ON t.task_description_id = td.id

INNER JOIN work_modes wm
    ON td.work_mode_id = wm.id

INNER JOIN user_departments ud
    ON t.user_id = ud.user_id
    AND ud.is_primary = 1

WHERE DATE(t.work_date)
      BETWEEN ? AND ?

AND wm.name <> 'Away-Time'
";

$params = [$startDate, $endDate];
$types  = "ss";


// ======================================================
// DEPARTMENT FILTER
// ======================================================

if (!empty($departmentIds)) {

    $placeholders = implode(
        ',',
        array_fill(0, count($departmentIds), '?')
    );

    $sql .= "
        AND ud.department_id IN ($placeholders)
    ";

    $params = array_merge(
        $params,
        $departmentIds
    );

    $types .= str_repeat(
        'i',
        count($departmentIds)
    );
}


// ======================================================
// EMPLOYEE FILTER
// ======================================================

if (!empty($userIds)) {

    $placeholders = implode(
        ',',
        array_fill(0, count($userIds), '?')
    );

    $sql .= "
        AND t.user_id IN ($placeholders)
    ";

    $params = array_merge(
        $params,
        $userIds
    );

    $types .= str_repeat(
        'i',
        count($userIds)
    );
}


// ======================================================
// GROUP
// ======================================================

$sql .= "
GROUP BY
    td.id,
    td.description

ORDER BY
    total_hours DESC
";


$stmt = $conn->prepare($sql);

if (!$stmt) {
    echo json_encode([
        "success" => false,
        "message" => $conn->error
    ]);
    exit;
}

$stmt->bind_param(
    $types,
    ...$params
);

$stmt->execute();

$result = $stmt->get_result();


// ======================================================
// RESULT
// ======================================================

$labels = [];
$values = [];
$list   = [];

while ($row = $result->fetch_assoc()) {

    $taskName = $row['task_name'] ?? "Unspecified";

    $totalHours = round(
        floatval($row['total_hours']),
        2
    );

    $labels[] = $taskName;
    $values[] = $totalHours;

    $list[] = [
        "task_name"   => $taskName,
        "task_count"  => intval($row['task_count']),
        "total_hours" => $totalHours
    ];
}


// ======================================================
// DEPARTMENT NAME
// ======================================================

$deptName = "All Departments";

if (!empty($departmentIds)) {

    $placeholders = implode(
        ',',
        array_fill(0, count($departmentIds), '?')
    );

    $deptSql = "
        SELECT name
        FROM departments
        WHERE id IN ($placeholders)
        ORDER BY name
    ";

    $deptStmt = $conn->prepare($deptSql);

    $deptTypes = str_repeat(
        'i',
        count($departmentIds)
    );

    $deptStmt->bind_param(
        $deptTypes,
        ...$departmentIds
    );

    $deptStmt->execute();

    $deptResult = $deptStmt->get_result();

    $deptNames = [];

    while ($deptRow = $deptResult->fetch_assoc()) {
        $deptNames[] = $deptRow['name'];
    }

    if (!empty($deptNames)) {

        $deptName = count($deptNames) <= 2
            ? implode(", ", $deptNames)
            : count($deptNames) . " Departments";
    }
}


// ======================================================
// EMPLOYEE NAMES
// ======================================================

$employeeNames = [];

if (!empty($userIds)) {

    $placeholders = implode(
        ',',
        array_fill(0, count($userIds), '?')
    );

    $empSql = "
        SELECT
            id,
            CONCAT(first_name, ' ', last_name) AS employee_name
        FROM users
        WHERE id IN ($placeholders)
        ORDER BY first_name, last_name
    ";

    $empStmt = $conn->prepare($empSql);

    $empTypes = str_repeat(
        'i',
        count($userIds)
    );

    $empStmt->bind_param(
        $empTypes,
        ...$userIds
    );

    $empStmt->execute();

    $empResult = $empStmt->get_result();

    while ($empRow = $empResult->fetch_assoc()) {
        $employeeNames[] = $empRow['employee_name'];
    }
}


// ======================================================
// EMPLOYEE DISPLAY NAME
// ======================================================

$employeeName = "";

if (count($employeeNames) === 1) {

    $employeeName = $employeeNames[0];

}


// ======================================================
// RESPONSE
// ======================================================

echo json_encode([
    "success"       => true,
    "deptName"      => $deptName,
    "employeeName"  => $employeeName,
    "employeeNames" => $employeeNames,
    "labels"        => $labels,
    "values"        => $values,
    "list"          => $list
]);