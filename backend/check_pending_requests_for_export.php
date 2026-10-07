<?php
session_start();
require 'connection_db.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit;
}

$role = $_SESSION['role'];
$allowed = ['admin', 'hr', 'executive', 'supervisor'];
if (!in_array($role, $allowed, true)) {
    echo json_encode(["status" => "error", "message" => "Forbidden"]);
    exit;
}

$start = $_GET['start'] ?? null;
$end   = $_GET['end'] ?? null;
$userId = $_GET['user_id'] ?? null;            // optional
$dept   = $_GET['department'] ?? null;         // optional: numeric, 'all', empty

if (!$start || !$end) {
    echo json_encode(["status" => "error", "message" => "Missing start/end"]);
    exit;
}

$startDate = date('Y-m-d', strtotime($start));
$endDate   = date('Y-m-d', strtotime($end));

/**
 * =========================================================
 * Build target users list
 * =========================================================
 *
 * user_id = specific user
 * department = specific department ID
 * department = "all" = all departments
 * department empty/null = all departments
 */

$targetUsers = [];

if ($userId) {

    // =====================================================
    // SPECIFIC USER
    // =====================================================

    $uid = (int)$userId;

    $stmt = $conn->prepare("
        SELECT
            id,
            CONCAT(first_name, ' ', last_name) AS name
        FROM users
        WHERE id = ?
          AND status = 'active'
        LIMIT 1
    ");

    $stmt->bind_param("i", $uid);
    $stmt->execute();

    $row = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$row) {
        echo json_encode([
            "status" => "error",
            "message" => "User not found or inactive"
        ]);
        exit;
    }

    $targetUsers[] = [
        "id" => (int)$row['id'],
        "name" => $row['name']
    ];
} else {

    // =====================================================
    // SPECIFIC DEPARTMENT
    // =====================================================

    if ($dept !== null && $dept !== '' && $dept !== 'all') {

        $deptId = (int)$dept;

        $stmt = $conn->prepare("
            SELECT DISTINCT
                u.id,
                CONCAT(u.first_name, ' ', u.last_name) AS name
            FROM users u
            INNER JOIN user_departments ud
                ON ud.user_id = u.id
            WHERE ud.department_id = ?
              AND u.status = 'active'
            ORDER BY u.last_name, u.first_name
        ");

        $stmt->bind_param("i", $deptId);
        $stmt->execute();

        $res = $stmt->get_result();

        while ($r = $res->fetch_assoc()) {
            $targetUsers[] = [
                "id" => (int)$r['id'],
                "name" => $r['name']
            ];
        }

        $stmt->close();
    } else {

        // =================================================
        // ALL DEPARTMENTS
        // =================================================
        //
        // "All Departments" means EVERY active user.
        //
        // Do NOT join user_departments here because users
        // without a department mapping must still be included.
        //

        $stmt = $conn->prepare("
        SELECT
            id,
            CONCAT(first_name, ' ', last_name) AS name
        FROM users
        WHERE status = 'active'
        ORDER BY last_name, first_name
    ");

        $stmt->execute();

        $res = $stmt->get_result();

        while ($r = $res->fetch_assoc()) {
            $targetUsers[] = [
                "id" => (int)$r['id'],
                "name" => $r['name']
            ];
        }

        $stmt->close();
    }
}

if (count($targetUsers) === 0) {
    echo json_encode(["status" => "success", "has_pending" => false, "summary" => [], "details" => []]);
    exit;
}

$userIds = array_map(fn($u) => (int)$u['id'], $targetUsers);
$placeholders = implode(',', array_fill(0, count($userIds), '?'));
$types = str_repeat('i', count($userIds));

/* =========================================================
   1) ✅ Pending OT (ot_requests.status = 'pending')
   tracker_date BETWEEN start/end
========================================================= */
$sqlOT = "
  SELECT user_id, COUNT(*) AS cnt
  FROM ot_requests
  WHERE status = 'pending'
    AND tracker_date BETWEEN ? AND ?
    AND user_id IN ($placeholders)
  GROUP BY user_id
";
$stmt = $conn->prepare($sqlOT);
$stmt->bind_param("ss" . $types, $startDate, $endDate, ...$userIds);
$stmt->execute();
$res = $stmt->get_result();
$pendingOT = [];
while ($r = $res->fetch_assoc()) $pendingOT[(int)$r['user_id']] = (int)$r['cnt'];
$stmt->close();

/* =========================================================
   2) ✅ Pending DTR Amendments
   ---------------------------------------------------------
   IMPORTANT:
   DTR filtering must use work_date, NOT date.

   work_date represents the employee's shift/work day.

   This is critical for midnight-crossing logs such as:

       work_date = 2026-07-21
       date      = 2026-07-22
       start     = 01:25
       end       = 01:25

   The request still belongs to the July 21 shift.

   Search both active and archived task logs.
========================================================= */

$sqlDTR = "
    SELECT a.user_id, COUNT(*) AS cnt
    FROM dtr_amendments a
    WHERE a.status = 'Pending'
      AND a.user_id IN ($placeholders)
      AND (
            EXISTS (
                SELECT 1
                FROM task_logs tl
                WHERE tl.id = a.log_id
                  AND tl.work_date BETWEEN ? AND ?
            )
            OR
            EXISTS (
                SELECT 1
                FROM task_logs_archive tla
                WHERE tla.id = a.log_id
                  AND tla.work_date BETWEEN ? AND ?
            )
      )
    GROUP BY a.user_id
";

$stmt = $conn->prepare($sqlDTR);

$stmt->bind_param(
    $types . "ssss",
    ...array_merge(
        $userIds,
        [$startDate, $endDate, $startDate, $endDate]
    )
);

$stmt->execute();

$res = $stmt->get_result();

$pendingDTR = [];

while ($r = $res->fetch_assoc()) {
    $pendingDTR[(int)$r['user_id']] = (int)$r['cnt'];
}

$stmt->close();


/* =========================================================
   3) ✅ Pending Task Insertions (task_insertion_requests.status = 'Pending')
   date BETWEEN start/end
========================================================= */
$sqlTaskIns = "
  SELECT user_id, COUNT(*) AS cnt
  FROM task_insertion_requests
  WHERE status = 'Pending'
    AND date BETWEEN ? AND ?
    AND user_id IN ($placeholders)
  GROUP BY user_id
";
$stmt = $conn->prepare($sqlTaskIns);
$stmt->bind_param("ss" . $types, $startDate, $endDate, ...$userIds);
$stmt->execute();
$res = $stmt->get_result();
$pendingTaskIns = [];
while ($r = $res->fetch_assoc()) $pendingTaskIns[(int)$r['user_id']] = (int)$r['cnt'];
$stmt->close();


/* =========================================================
   4) ✅ Pending Leave (leave_requests.status = 'Pending')
   Overlap rule: start_date <= end AND end_date >= start
========================================================= */
$sqlLeave = "
  SELECT user_id, COUNT(*) AS cnt
  FROM leave_requests
  WHERE status = 'Pending'
    AND start_date <= ?
    AND end_date >= ?
    AND user_id IN ($placeholders)
  GROUP BY user_id
";
$stmt = $conn->prepare($sqlLeave);
$stmt->bind_param("ss" . $types, $endDate, $startDate, ...$userIds);
$stmt->execute();
$res = $stmt->get_result();
$pendingLeave = [];
while ($r = $res->fetch_assoc()) $pendingLeave[(int)$r['user_id']] = (int)$r['cnt'];
$stmt->close();

/* =========================================================
   Build response
========================================================= */
$details = [];
$totOT = 0;
$totDTR = 0;
$totTaskIns = 0;
$totLeave = 0;

foreach ($targetUsers as $u) {
    $uid = (int)$u['id'];
    $ot  = $pendingOT[$uid] ?? 0;
    $dtr = $pendingDTR[$uid] ?? 0;
    $tins = $pendingTaskIns[$uid] ?? 0;
    $lv  = $pendingLeave[$uid] ?? 0;

    if ($ot || $dtr || $tins || $lv) {
        $details[] = [
            "user_id" => $uid,
            "name" => $u['name'],
            "pending_ot" => $ot,
            "pending_dtr" => $dtr,
            "pending_task_insertion" => $tins,
            "pending_leave" => $lv
        ];
    }

    $totOT += $ot;
    $totDTR += $dtr;
    $totTaskIns += $tins;
    $totLeave += $lv;
}

$hasPending = ($totOT + $totDTR + $totTaskIns + $totLeave) > 0;

echo json_encode([
    "status" => "success",
    "has_pending" => $hasPending,
    "summary" => [
        "pending_ot" => $totOT,
        "pending_dtr" => $totDTR,
        "pending_task_insertion" => $totTaskIns,
        "pending_leave" => $totLeave,
        "affected_employees" => count($details)
    ],
    "details" => $details
]);
