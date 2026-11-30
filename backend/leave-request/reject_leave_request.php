
<?php

session_start();
require '../connection_db.php';

header('Content-Type: application/json');

$userId   = (int) ($_SESSION['user_id'] ?? 0);
$userRole = strtolower($_SESSION['role'] ?? '');

$data = json_decode(file_get_contents("php://input"), true) ?? [];

$requestId  = (int) ($data['request_id'] ?? 0);
$selectedIds = $data['selected_ids'] ?? [];
$remarks    = trim($data['remarks'] ?? '');

if (
    !$userId ||
    !$requestId ||
    !is_array($selectedIds) ||
    empty($selectedIds) ||
    $remarks === ''
) {
    echo json_encode([
        "status" => "error",
        "message" => "Select at least one pending leave entry and provide rejection remarks."
    ]);
    exit;
}

// Normalize and deduplicate child IDs.
$selectedIds = array_values(array_unique(array_filter(
    array_map('intval', $selectedIds),
    fn($id) => $id > 0
)));

if (empty($selectedIds)) {
    echo json_encode([
        "status" => "error",
        "message" => "No valid leave entries were selected."
    ]);
    exit;
}

function bindDynamicParams(
    mysqli_stmt $stmt,
    string $types,
    array &$params
): void {
    $refs = [];

    foreach ($params as $key => &$value) {
        $refs[$key] = &$value;
    }

    $stmt->bind_param($types, ...$refs);
}

$conn->begin_transaction();

try {

    /* ----------------------------------------
       1. FETCH AND LOCK PARENT REQUEST
    ---------------------------------------- */
    $stmt = $conn->prepare("
        SELECT *
        FROM leave_requests
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->bind_param("i", $requestId);
    $stmt->execute();

    $req = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$req || $req['status'] !== 'Pending') {
        throw new Exception("This leave request is no longer rejectable.");
    }

    /* ----------------------------------------
       2. PREVENT SELF-REJECTION
    ---------------------------------------- */
    if (
        (int) $req['user_id'] === $userId &&
        !in_array($userRole, ['admin', 'hr', 'executive'], true)
    ) {
        throw new Exception("Cannot reject your own request.");
    }

    /* ----------------------------------------
       3. CHECK PERMISSIONS
    ---------------------------------------- */
    $allowed = in_array(
        $userRole,
        ['admin', 'hr', 'executive'],
        true
    );

    if (in_array($userRole, ['supervisor', 'manager-supervisor'], true)) {

        $targetUserId = (int) $req['user_id'];

        $chk = $conn->prepare("
            SELECT 1
            FROM user_departments ud_req
            JOIN user_departments ud_sup
              ON ud_req.department_id = ud_sup.department_id
            WHERE ud_req.user_id = ?
              AND ud_sup.user_id = ?
            LIMIT 1
        ");

        $chk->bind_param("ii", $targetUserId, $userId);
        $chk->execute();

        $sameDepartment = $chk->get_result()->num_rows > 0;
        $chk->close();

        $allowed =
            $sameDepartment ||
            (int) $req['recipient_id'] === $userId;
    }

    if (!$allowed) {
        throw new Exception("Access denied.");
    }

    /* ----------------------------------------
       4. FETCH AND LOCK SELECTED CHILD ENTRIES
    ---------------------------------------- */
    $placeholders = implode(
        ',',
        array_fill(0, count($selectedIds), '?')
    );

    $sql = "
        SELECT id, status
        FROM leave_request_dates
        WHERE leave_request_id = ?
          AND id IN ($placeholders)
        FOR UPDATE
    ";

    $stmt = $conn->prepare($sql);

    $params = array_merge([$requestId], $selectedIds);
    $types = str_repeat('i', count($params));

    bindDynamicParams($stmt, $types, $params);

    $stmt->execute();
    $result = $stmt->get_result();

    $selectedRows = [];

    while ($row = $result->fetch_assoc()) {
        $selectedRows[] = $row;
    }

    $stmt->close();

    if (count($selectedRows) !== count($selectedIds)) {
        throw new Exception(
            "One or more selected entries do not belong to this request."
        );
    }

    foreach ($selectedRows as $row) {
        if ($row['status'] !== 'Pending') {
            throw new Exception(
                "One or more selected entries have already been processed. Refresh and try again."
            );
        }
    }

    /* ----------------------------------------
       5. REJECT ONLY SELECTED PENDING ENTRIES
    ---------------------------------------- */
    /*$rejectStmt = $conn->prepare("
        UPDATE leave_request_dates
        SET status = 'Rejected'
        WHERE id = ?
          AND leave_request_id = ?
          AND status = 'Pending'
    ");

    $rejectedCount = 0;

    foreach ($selectedRows as $row) {

        $entryId = (int) $row['id'];

        $rejectStmt->bind_param("ii", $entryId, $requestId);
        $rejectStmt->execute();

        if ($rejectStmt->affected_rows !== 1) {
            throw new Exception(
                "A selected entry could not be rejected. No changes were saved."
            );
        }

        $rejectedCount++;
    }

    $rejectStmt->close();*/


    /* ----------------------------------------
   5. REJECT ALL REMAINING PENDING ENTRIES
---------------------------------------- */

    $rejectStmt = $conn->prepare("
    UPDATE leave_request_dates
    SET status = 'Rejected'
    WHERE leave_request_id = ?
      AND status = 'Pending'
");

    $rejectStmt->bind_param("i", $requestId);
    $rejectStmt->execute();

    $rejectedCount = $rejectStmt->affected_rows;

    $rejectStmt->close();


    /* ----------------------------------------
       6. CALCULATE PARENT REQUEST STATUS
    ---------------------------------------- */
    $countStmt = $conn->prepare("
        SELECT
            SUM(status = 'Pending') AS pending_count,
            SUM(status = 'Approved') AS approved_count,
            SUM(status = 'Rejected') AS rejected_count
        FROM leave_request_dates
        WHERE leave_request_id = ?
    ");

    $countStmt->bind_param("i", $requestId);
    $countStmt->execute();

    $counts = $countStmt->get_result()->fetch_assoc();
    $countStmt->close();

    $pendingCount  = (int) ($counts['pending_count'] ?? 0);
    $approvedCount = (int) ($counts['approved_count'] ?? 0);
    $totalRejected = (int) ($counts['rejected_count'] ?? 0);

    if ($pendingCount > 0) {
        $parentStatus = 'Pending';
    } elseif ($approvedCount > 0) {
        // Some dates were approved and others rejected.
        $parentStatus = 'Approved';
    } else {
        $parentStatus = 'Rejected';
    }

    /* ----------------------------------------
       7. UPDATE PARENT REQUEST METADATA
    ---------------------------------------- */
    $updateParent = $conn->prepare("
        UPDATE leave_requests
        SET status = ?,
            remarks = ?,
            checked_by = ?,
            checked_by_role = ?,
            updated_at = NOW()
        WHERE id = ?
    ");

    $updateParent->bind_param(
        "ssisi",
        $parentStatus,
        $remarks,
        $userId,
        $userRole,
        $requestId
    );

    $updateParent->execute();
    $updateParent->close();

    $conn->commit();

    echo json_encode([
        "status" => "success",
        "message" => "Selected leave entries rejected successfully.",
        "parent_status" => $parentStatus,
        "rejected_count" => $rejectedCount,
        "pending_count" => $pendingCount,
        "approved_count" => $approvedCount,
        "total_rejected_count" => $totalRejected
    ]);
} catch (Throwable $e) {

    $conn->rollback();

    echo json_encode([
        "status" => "error",
        "message" => $e->getMessage()
    ]);
}
