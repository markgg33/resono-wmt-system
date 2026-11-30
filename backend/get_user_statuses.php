
<?php
session_start();
require_once "connection_db.php";

header("Content-Type: application/json");

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    echo json_encode([
        "success" => false,
        "message" => "Unauthorized"
    ]);
    exit;
}

$role = $_SESSION['role'];

$allowedRoles = [
    "executive",
    "client",
    "admin",
    "user",
    "supervisor",
    "manager-supervisor",
    "hr"
];

if (!in_array($role, $allowedRoles, true)) {
    echo json_encode([
        "success" => false,
        "message" => "Access denied"
    ]);
    exit;
}

$mode = $_GET['mode'] ?? "dashboard";

$filter = isset($_GET['department_id']) &&
    $_GET['department_id'] !== ''
    ? intval($_GET['department_id'])
    : null;

$where = "WHERE 1=1";
$params = [];
$types = "";

// Exclude client users globally
$where .= " AND u.role != 'client'";

// Dashboard or widget mode: only online users
if (in_array($mode, ["dashboard", "widget"], true)) {

    $where .= " AND u.is_online = 1";

    // Supervisor department restriction
    if (in_array($role, [
        "supervisor",
        "manager-supervisor",
        "client"
    ], true)) {

        $supSql = "
            SELECT department_id
            FROM user_departments
            WHERE user_id = ?
        ";

        $stmt = $conn->prepare($supSql);
        $stmt->bind_param("i", $_SESSION['user_id']);
        $stmt->execute();

        $supRes = $stmt->get_result();

        $supDepartments = [];

        while ($row = $supRes->fetch_assoc()) {
            $supDepartments[] = (int)$row['department_id'];
        }

        $stmt->close();

        if ($filter) {

            if (in_array($filter, $supDepartments, true)) {

                $where .= " AND d.id = ?";
                $types .= "i";
                $params[] = $filter;
            } else {

                echo json_encode([
                    "success" => false,
                    "message" => "Unauthorized department filter"
                ]);
                exit;
            }
        } elseif (!empty($supDepartments)) {

            $in = implode(
                ",",
                array_fill(0, count($supDepartments), "?")
            );

            $where .= " AND d.id IN ($in)";

            $types .= str_repeat("i", count($supDepartments));

            $params = array_merge(
                $params,
                $supDepartments
            );
        }
    } elseif ($filter) {

        $where .= " AND d.id = ?";
        $types .= "i";
        $params[] = $filter;
    }
}

// ============================================
// FETCH USERS
// ============================================

$sql = "
    SELECT
        u.id,
        CONCAT(u.first_name, ' ', u.last_name) AS full_name,
        d.name AS department,
        u.is_online,
        u.profile_image

    FROM users u

    LEFT JOIN user_departments ud
        ON u.id = ud.user_id
        AND ud.is_primary = 1

    LEFT JOIN departments d
        ON ud.department_id = d.id

    $where

    GROUP BY u.id
";

$stmt = $conn->prepare($sql);

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();

$result = $stmt->get_result();

$users = [];

// ============================================
// FETCH LATEST TASK
// ============================================

$latestSql = "
    SELECT
        CONCAT(w.name, ' - ', td.description) AS latest_task,
        w.name AS work_mode,
        td.description AS task_description,
        t.start_time,
        t.end_time,
        t.work_date,
        t.id

    FROM task_logs t

    LEFT JOIN work_modes w
        ON t.work_mode_id = w.id

    LEFT JOIN task_descriptions td
        ON t.task_description_id = td.id

    WHERE t.user_id = ?

    ORDER BY
        t.work_date DESC,
        t.start_time DESC,
        t.id DESC

    LIMIT 1
";

// Prepare once instead of preparing for every user
$stmt2 = $conn->prepare($latestSql);

while ($row = $result->fetch_assoc()) {

    // Retrieve latest task based on actual work chronology
    $stmt2->bind_param("i", $row['id']);
    $stmt2->execute();

    $latestRes = $stmt2->get_result();
    $latestRow = $latestRes->fetch_assoc();

    $task = $latestRow['latest_task'] ?? "No recent task";

    $modeName = strtolower(
        $latestRow['work_mode'] ?? ""
    );

    $taskDesc = strtolower(
        trim($latestRow['task_description'] ?? "")
    );

    $timeTagged = $latestRow['start_time'] ?? null;

    // ============================================
    // EXCLUDE END SHIFT USERS
    // ============================================

    if (
        in_array($mode, ["dashboard", "widget"], true) &&
        (
            $taskDesc === "end shift" ||
            stripos($task, "end shift") !== false
        )
    ) {
        continue;
    }

    // ============================================
    // DETERMINE USER STATUS
    // ============================================

    if ($row['is_online']) {

        if (
            strpos($modeName, "away") !== false ||
            strpos($modeName, "meeting") !== false
        ) {

            $status = "away";
        } elseif (!$latestRow) {

            $status = "online";
        } else {

            $status = "active";
        }
    } else {

        $status = "offline";
    }

    // ============================================
    // PROFILE IMAGE
    // ============================================

    $profileImage = !empty($row['profile_image'])
        ? "../" . $row['profile_image']
        : "../assets/default-avatar.jpg";

    // ============================================
    // RESPONSE
    // ============================================

    $users[] = [
        "full_name"     => $row['full_name'],
        "department"    => $row['department'] ?: "Unassigned",
        "latest_task"   => $task,
        "status"        => $status,
        "time_tagged"   => $timeTagged,
        "profile_image" => $profileImage
    ];
}

$stmt2->close();
$stmt->close();

echo json_encode([
    "success" => true,
    "users" => $users
]);
