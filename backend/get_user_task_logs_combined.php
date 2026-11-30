<?php
/*
//WORKING VERSION OF VIEWING BOTH TASK_LOGS AND ARCHIVE
require 'connection_db.php';
session_start();
header('Content-Type: application/json');

/*$user_id = $_SESSION['user_id'] ?? null;
if (!$user_id) {
    echo json_encode(['status' => 'error', 'message' => 'User not logged in']);
    exit;
}

$user_role = $_SESSION['role'] ?? '';
$canViewOthers = in_array($user_role, ['admin', 'hr', 'executive', 'supervisor']);

// 🔹 Determine which user's logs to fetch
if ($canViewOthers && isset($_GET['target_user_id']) && $_GET['target_user_id'] !== '') {
    $user_id = intval($_GET['target_user_id']); // ✅ selected user (tracker summary)
} else {
    $user_id = intval($_SESSION['user_id']); // ✅ self-view (default)
}

if (!$user_id) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid user']);
    exit;
}


// Optional date range
$start_date = $_GET['start_date'] ?? null;
$end_date   = $_GET['end_date'] ?? null;

// Build query dynamically
$filter = "";
$params = [];
$types  = "ii"; // first two are user_id twice (for union below)

if ($start_date && $end_date) {
    $filter = " AND t.date BETWEEN ? AND ? ";
    $params = [$user_id, $user_id, $start_date, $end_date];
    $types .= "ss"; // add two string params for date range
} else {
    $params = [$user_id, $user_id];
}

// Main combined query (active + archive)
$sql = "
SELECT 
    t.id,
    w.name AS work_mode,
    d.description AS task_description,
    t.date,
    t.start_time,
    t.end_time,
    t.total_duration,
    t.remarks,
    t.volume_remark,
    t.source
FROM (
    SELECT 
        id, work_mode_id, task_description_id, date, start_time, end_time, total_duration, remarks, volume_remark, 'active' AS source
    FROM task_logs
    WHERE user_id = ?
    UNION ALL
    SELECT 
        id, work_mode_id, task_description_id, date, start_time, end_time, total_duration, remarks, volume_remark, 'archive' AS source
    FROM task_logs_archive
    WHERE user_id = ?
) AS t
JOIN work_modes w ON t.work_mode_id = w.id
JOIN task_descriptions d ON t.task_description_id = d.id
" . ($filter ? "WHERE t.date BETWEEN ? AND ?" : "") . "
ORDER BY t.date ASC, t.start_time ASC
";

// Prepare statement
$stmt = $conn->prepare($sql);
if (!$stmt) {
    echo json_encode(['status' => 'error', 'message' => 'Failed to prepare statement: ' . $conn->error]);
    exit;
}

// Bind parameters dynamically
$stmt->bind_param($types, ...$params);

if (!$stmt->execute()) {
    echo json_encode(['status' => 'error', 'message' => 'Execution failed: ' . $stmt->error]);
    exit;
}

$result = $stmt->get_result();
$logs = [];

while ($row = $result->fetch_assoc()) {
    $logs[] = $row;
}

if (empty($logs)) {
    echo json_encode(['status' => 'success', 'logs' => []]);
} else {
    echo json_encode(['status' => 'success', 'logs' => $logs]);
}

$stmt->close();
$conn->close();


require 'connection_db.php';
session_start();
header('Content-Type: application/json');

$user_role = $_SESSION['role'] ?? '';
$canViewOthers = in_array($user_role, ['admin', 'hr', 'executive', 'supervisor']);

if ($canViewOthers && isset($_GET['target_user_id']) && $_GET['target_user_id'] !== '') {
    $user_id = intval($_GET['target_user_id']);
} else {
    $user_id = intval($_SESSION['user_id']);
}

if (!$user_id) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid user']);
    exit;
}

$start_date = $_GET['start_date'] ?? null;
$end_date   = $_GET['end_date'] ?? null;

$params = [$user_id, $user_id];
$types  = "ii";

$filter = "";
if ($start_date && $end_date) {
    $filter = "WHERE t.work_date BETWEEN ? AND ?";
    $params[] = $start_date;
    $params[] = $end_date;
    $types .= "ss";
}

$sql = "
SELECT 
    t.unified_id AS id,
    w.name AS work_mode,
    d.description AS task_description,
    t.date,
    t.work_date,
    t.call_time,
    t.start_time,
    t.end_time,
    t.total_duration,
    t.remarks,
    t.volume_remark,
    t.source
FROM (
    SELECT 
        id AS unified_id,
        id,
        work_mode_id,
        task_description_id,
        date,
        work_date,
        call_time,
        start_time,
        end_time,
        total_duration,
        remarks,
        volume_remark,
        'active' AS source
    FROM task_logs
    WHERE user_id = ?

    UNION ALL

    SELECT
        COALESCE(original_id, id) AS unified_id,
        id,
        work_mode_id,
        task_description_id,
        date,
        work_date,
        NULL AS call_time,
        start_time,
        end_time,
        total_duration,
        remarks,
        volume_remark,
        'archive' AS source
    FROM task_logs_archive
    WHERE user_id = ?
) AS t
JOIN work_modes w ON t.work_mode_id = w.id
JOIN task_descriptions d ON t.task_description_id = d.id
$filter
ORDER BY t.work_date ASC, t.start_time ASC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);

if (!$stmt->execute()) {
    echo json_encode(['status' => 'error', 'message' => 'Execution failed: ' . $stmt->error]);
    exit;
}

$result = $stmt->get_result();
$logs = [];
while ($row = $result->fetch_assoc()) $logs[] = $row;

echo json_encode(['status' => 'success', 'logs' => $logs]);

$stmt->close();
$conn->close();
*/

//RECENT WORKING VERSION
/*
require 'connection_db.php';
session_start();
header('Content-Type: application/json');

$user_role = $_SESSION['role'] ?? '';
$canViewOthers = in_array($user_role, ['admin', 'hr', 'executive', 'supervisor']);

if ($canViewOthers && isset($_GET['target_user_id']) && $_GET['target_user_id'] !== '') {
    $user_id = intval($_GET['target_user_id']);
} else {
    $user_id = intval($_SESSION['user_id']);
}

if (!$user_id) {
    echo json_encode(['status' => 'error', 'message' => 'Invalid user']);
    exit;
}

$start_date = $_GET['start_date'] ?? null;
$end_date   = $_GET['end_date'] ?? null;

$params = [$user_id, $user_id];
$types  = "ii";

/*$filter = "";
if ($start_date && $end_date) {
    $filter = "WHERE t.work_date <= ? AND COALESCE(t.end_date, t.work_date) >= ?";
    $params[] = $end_date;
    $params[] = $start_date;
    $types .= "ss";
}

$overlap = ($_GET['overlap'] ?? '0') === '1';

$filter = "";
if ($start_date && $end_date) {
    if ($overlap) {
        $filter = "WHERE t.work_date <= ? AND COALESCE(t.end_date, t.work_date) >= ?";
        $params[] = $end_date;
        $params[] = $start_date;
        $types .= "ss";
    } else {
        // ✅ strict: only rows whose work_date is in the requested window
        $filter = "WHERE t.work_date BETWEEN ? AND ?";
        $params[] = $start_date;
        $params[] = $end_date;
        $types .= "ss";
    }
}

$sql = "
SELECT 
    t.unified_id AS id,
    w.name AS work_mode,
    d.description AS task_description,
    t.date,
    t.work_date,
    t.end_date,
    t.call_time,
    t.start_time,
    t.end_time,
    t.total_duration,
    t.remarks,
    t.volume_remark,
    t.source
FROM (
    SELECT 
        id AS unified_id,
        id,
        work_mode_id,
        task_description_id,
        date,
        work_date,
        end_date,
        call_time,
        start_time,
        end_time,
        total_duration,
        remarks,
        volume_remark,
        'active' AS source
    FROM task_logs
    WHERE user_id = ?

    UNION ALL

    SELECT
        COALESCE(original_id, id) AS unified_id,
        id,
        work_mode_id,
        task_description_id,
        date,
        work_date,
        end_date,
        NULL AS call_time,
        start_time,
        end_time,
        total_duration,
        remarks,
        volume_remark,
        'archive' AS source
    FROM task_logs_archive
    WHERE user_id = ?
) AS t
JOIN work_modes w ON t.work_mode_id = w.id
JOIN task_descriptions d ON t.task_description_id = d.id
$filter
ORDER BY
  t.work_date ASC,
  CASE WHEN LOWER(d.description) LIKE '%end shift%' THEN 1 ELSE 0 END ASC,
  (TIME_TO_SEC(t.start_time) + CASE WHEN COALESCE(t.end_date, t.date, t.work_date) > t.work_date THEN 86400 ELSE 0 END) ASC,
  t.id ASC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);

if (!$stmt->execute()) {
    echo json_encode(['status' => 'error', 'message' => 'Execution failed: ' . $stmt->error]);
    exit;
}

$result = $stmt->get_result();
$logs = [];
while ($row = $result->fetch_assoc()) $logs[] = $row;

echo json_encode(['status' => 'success', 'logs' => $logs]);

$stmt->close();
$conn->close();
*/

require 'connection_db.php';
session_start();

header('Content-Type: application/json');
date_default_timezone_set('Asia/Manila');

$user_role = $_SESSION['role'] ?? '';

$canViewOthers = in_array(
    $user_role,
    ['admin', 'hr', 'executive', 'supervisor', 'manager-supervisor'],
    true
);

if (
    $canViewOthers &&
    isset($_GET['target_user_id']) &&
    $_GET['target_user_id'] !== ''
) {
    $user_id = (int) $_GET['target_user_id'];
} else {
    $user_id = (int) ($_SESSION['user_id'] ?? 0);
}

if (!$user_id) {
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid user'
    ]);
    exit;
}

$start_date = $_GET['start_date'] ?? null;
$end_date   = $_GET['end_date'] ?? null;

$overlap  = ($_GET['overlap'] ?? '0') === '1';
$openOnly = ($_GET['open_only'] ?? '0') === '1';

$today = date('Y-m-d');
$current_work_date = null;



/*
|--------------------------------------------------------------------------
| 1. AUTOMATIC WORK DATE RESOLUTION
|--------------------------------------------------------------------------
|
| RULES:
|
| 1. If there are no task logs, display today's tracker.
|
| 2. If the latest work date is today, display today's tasks,
|    even if End Shift has already been tagged.
|
| 3. If the latest work date is from a previous day:
|      - If End Shift exists, transition to today's tracker.
|      - If End Shift does not exist, retain the previous
|        work date because the shift is still ongoing.
|
| 4. Ignore future work dates.
|
*/

$isAutomaticDisplay = (
    empty($start_date) &&
    empty($end_date) &&
    !$openOnly
);

if ($isAutomaticDisplay) {

    // -------------------------------------------------
    // FIND THE LATEST VALID WORK DATE
    // -------------------------------------------------

    $stmt = $conn->prepare("
        SELECT logs.work_date
        FROM (
            SELECT
                COALESCE(work_date, date) AS work_date
            FROM task_logs
            WHERE user_id = ?

            UNION ALL

            SELECT
                COALESCE(work_date, date) AS work_date
            FROM task_logs_archive
            WHERE user_id = ?
        ) AS logs
        WHERE logs.work_date <= ?
        ORDER BY logs.work_date DESC
        LIMIT 1
    ");

    if (!$stmt) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Work date query preparation failed: ' . $conn->error
        ]);

        $conn->close();
        exit;
    }

    $stmt->bind_param(
        'iis',
        $user_id,
        $user_id,
        $today
    );

    if (!$stmt->execute()) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Work date query execution failed: ' . $stmt->error
        ]);

        $stmt->close();
        $conn->close();
        exit;
    }

    $latestLog = $stmt->get_result()->fetch_assoc();
    $stmt->close();


    // -------------------------------------------------
    // NO PREVIOUS TASKS
    // -------------------------------------------------

    if (!$latestLog || empty($latestLog['work_date'])) {

        $current_work_date = $today;
    } else {

        $latestWorkDate = $latestLog['work_date'];


        // ---------------------------------------------
        // IF THE LATEST WORK DATE IS TODAY
        //
        // Keep displaying today's tasks for the entire
        // calendar day, even after End Shift.
        // ---------------------------------------------

        if ($latestWorkDate === $today) {

            $current_work_date = $today;
        } else {

            // -----------------------------------------
            // CHECK WHETHER AN END SHIFT EXISTS
            // FOR THE LATEST WORK DATE
            //
            // Check both active and archived logs.
            // Do not rely on only the latest task row.
            // -----------------------------------------

            /*$endShiftStmt = $conn->prepare("
                SELECT 1
                FROM (
                    SELECT
                        COALESCE(work_date, date) AS work_date,
                        task_description_id
                    FROM task_logs
                    WHERE user_id = ?

                    UNION ALL

                    SELECT
                        COALESCE(work_date, date) AS work_date,
                        task_description_id
                    FROM task_logs_archive
                    WHERE user_id = ?
                ) AS logs
                WHERE logs.work_date = ?
                  AND logs.task_description_id = 11
                LIMIT 1
            ");*/

            $endShiftStmt = $conn->prepare("
    SELECT 1
    FROM (
        SELECT
            COALESCE(work_date, date) AS work_date,
            task_description_id
        FROM task_logs
        WHERE user_id = ?

        UNION ALL

        SELECT
            COALESCE(work_date, date) AS work_date,
            task_description_id
        FROM task_logs_archive
        WHERE user_id = ?
    ) AS logs

    INNER JOIN task_descriptions d
        ON d.id = logs.task_description_id

    WHERE logs.work_date = ?
      AND LOWER(TRIM(d.description)) LIKE 'end shift%'

    LIMIT 1
");

            if (!$endShiftStmt) {
                echo json_encode([
                    'status' => 'error',
                    'message' => 'End Shift query preparation failed: ' . $conn->error
                ]);

                $conn->close();
                exit;
            }

            $endShiftStmt->bind_param(
                'iis',
                $user_id,
                $user_id,
                $latestWorkDate
            );

            if (!$endShiftStmt->execute()) {
                echo json_encode([
                    'status' => 'error',
                    'message' => 'End Shift query execution failed: ' . $endShiftStmt->error
                ]);

                $endShiftStmt->close();
                $conn->close();
                exit;
            }

            $hasEndShift = (
                $endShiftStmt->get_result()->num_rows > 0
            );

            $endShiftStmt->close();


            // -----------------------------------------
            // DETERMINE CURRENT DISPLAY DATE
            // -----------------------------------------

            if ($hasEndShift) {

                // Previous work date has ended.
                // Start with today's empty tracker.
                $current_work_date = $today;
            } else {

                // No End Shift yet.
                // Continue displaying the previous shift.
                $current_work_date = $latestWorkDate;
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| 2. BUILD MAIN LOG QUERY
|--------------------------------------------------------------------------
*/

$params = [$user_id, $user_id];
$types  = "ii";

$conditions = [];

/*
 * Automatic display:
 * Retrieve only the resolved current work_date.
 */

if ($isAutomaticDisplay) {

    $conditions[] = "t.work_date = ?";

    $params[] = $current_work_date;
    $types .= "s";
} elseif ($start_date && $end_date) {

    /*
     * Manual date filtering:
     * Preserve existing behavior.
     */

    if ($overlap) {

        $conditions[] = "t.work_date <= ?";
        $conditions[] = "COALESCE(t.end_date, t.work_date) >= ?";

        $params[] = $end_date;
        $params[] = $start_date;
        $types .= "ss";
    } else {

        $conditions[] = "t.work_date BETWEEN ? AND ?";

        $params[] = $start_date;
        $params[] = $end_date;
        $types .= "ss";
    }
}

/*
 * Open-task-only lookup:
 * End Shift is not considered an active task.
 */

if ($openOnly) {

    $conditions[] = "t.end_time IS NULL";
    $conditions[] = "LOWER(TRIM(d.description)) NOT LIKE 'end shift%'";
}

$filter = !empty($conditions)
    ? "WHERE " . implode(" AND ", $conditions)
    : "";


/*
|--------------------------------------------------------------------------
| 3. FETCH ACTIVE + ARCHIVED LOGS
|--------------------------------------------------------------------------
*/

$sql = "
SELECT
    t.unified_id AS id,
    w.name AS work_mode,
    d.description AS task_description,
    t.date,
    t.work_date,
    t.end_date,
    TIME_FORMAT(t.call_time, '%H:%i:00') AS call_time,
    TIME_FORMAT(t.start_time, '%H:%i:00') AS start_time,
    TIME_FORMAT(t.end_time, '%H:%i:00') AS end_time,
    TIME_FORMAT(t.total_duration, '%H:%i:00') AS total_duration,
    t.remarks,
    t.volume_remark,
    t.hoop_eligible,
    t.source
FROM (
    SELECT
        id AS unified_id,
        id,
        work_mode_id,
        task_description_id,
        date,
        work_date,
        end_date,
        call_time,
        start_time,
        end_time,
        total_duration,
        remarks,
        volume_remark,
        hoop_eligible,
        'active' AS source
    FROM task_logs
    WHERE user_id = ?

    UNION ALL

    SELECT
        COALESCE(original_id, id) AS unified_id,
        id,
        work_mode_id,
        task_description_id,
        date,
        work_date,
        end_date,
        NULL AS call_time,
        start_time,
        end_time,
        total_duration,
        remarks,
        volume_remark,
        hoop_eligible,
        'archive' AS source
    FROM task_logs_archive
    WHERE user_id = ?
) AS t

JOIN work_modes w
    ON t.work_mode_id = w.id

JOIN task_descriptions d
    ON t.task_description_id = d.id

$filter

ORDER BY
    t.work_date ASC,

    CASE
        WHEN LOWER(TRIM(d.description)) LIKE 'end shift%'
        THEN 1
        ELSE 0
    END ASC,

    (
        TIME_TO_SEC(
            TIME_FORMAT(t.start_time, '%H:%i:00')
        )
        + CASE
            WHEN COALESCE(t.end_date, t.date, t.work_date) > t.work_date
            THEN 86400
            ELSE 0
        END
    ) ASC,

    t.id ASC
";


$stmt = $conn->prepare($sql);

if (!$stmt) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Query preparation failed: ' . $conn->error
    ]);

    $conn->close();
    exit;
}

$stmt->bind_param($types, ...$params);

if (!$stmt->execute()) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Execution failed: ' . $stmt->error
    ]);

    $stmt->close();
    $conn->close();
    exit;
}

$result = $stmt->get_result();

$logs = [];

while ($row = $result->fetch_assoc()) {
    $logs[] = $row;
}


/*
|--------------------------------------------------------------------------
| 4. RETURN RESPONSE
|--------------------------------------------------------------------------
*/

echo json_encode([
    'status' => 'success',
    'current_work_date' => $current_work_date,
    'logs' => $logs
]);

$stmt->close();
$conn->close();
