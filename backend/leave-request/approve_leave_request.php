
<?php

session_start();
require '../connection_db.php';

header('Content-Type: application/json');

$userId   = (int) ($_SESSION['user_id'] ?? 0);
$userRole = strtolower($_SESSION['role'] ?? '');

$data = json_decode(file_get_contents("php://input"), true) ?? [];

$requestId = (int) ($data['request_id'] ?? 0);
$selectedIds = $data['selected_ids'] ?? [];

if (
    !$userId ||
    !$requestId ||
    !is_array($selectedIds) ||
    empty($selectedIds)
) {
    echo json_encode([
        "status" => "error",
        "message" => "Select at least one pending leave entry to approve."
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

/**
 * Safely bind a dynamic list of parameters.
 */
function bindDynamicParams(mysqli_stmt $stmt, string $types, array &$params): void
{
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
        throw new Exception("This leave request is no longer approvable.");
    }

    /* ----------------------------------------
       2. PREVENT SELF-APPROVAL
    ---------------------------------------- */
    if (
        (int) $req['user_id'] === $userId &&
        !in_array($userRole, ['admin', 'hr', 'executive'], true)
    ) {
        throw new Exception("Cannot approve your own request.");
    }

    /* ----------------------------------------
       3. CHECK APPROVAL PERMISSIONS
    ---------------------------------------- */
    $allowed = in_array(
        $userRole,
        ['admin', 'hr', 'executive'],
        true
    );

    if ($userRole === 'supervisor') {
        $chk = $conn->prepare("
            SELECT 1
            FROM user_departments ud_req
            JOIN user_departments ud_sup
              ON ud_req.department_id = ud_sup.department_id
            WHERE ud_req.user_id = ?
              AND ud_sup.user_id = ?
            LIMIT 1
        ");

        $targetUserId = (int) $req['user_id'];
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
       4. FETCH ONLY THE SELECTED CHILD ENTRIES
          AND LOCK THEM
    ---------------------------------------- */
    $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));

    $sql = "
        SELECT id, leave_date, leave_type, availment, status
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

    // Every supplied ID must belong to this request.
    if (count($selectedRows) !== count($selectedIds)) {
        throw new Exception(
            "One or more selected leave entries do not belong to this request."
        );
    }

    // Do not reprocess previously approved or rejected entries.
    foreach ($selectedRows as $row) {
        if ($row['status'] !== 'Pending') {
            throw new Exception(
                "One or more selected entries have already been processed. Refresh and try again."
            );
        }
    }

    /* ----------------------------------------
       5. LOCK THE EMPLOYEE'S LEAVE BALANCES
    ---------------------------------------- */
    $targetUserId = (int) $req['user_id'];

    $balStmt = $conn->prepare("
        SELECT
            vacation_leave,
            sick_leave,
            emergency_leave,
            compassionate_leave
        FROM users
        WHERE id = ?
        FOR UPDATE
    ");

    $balStmt->bind_param("i", $targetUserId);
    $balStmt->execute();

    $balances = $balStmt->get_result()->fetch_assoc();
    $balStmt->close();

    if (!$balances) {
        throw new Exception("Employee account not found.");
    }

    $columnMap = [
        'Vacation Leave'      => 'vacation_leave',
        'Sick Leave'          => 'sick_leave',
        'Emergency Leave'     => 'emergency_leave',
        'Compassionate Leave' => 'compassionate_leave'
    ];

    $hasUnpaid = false;

    /* ----------------------------------------
       6. PROCESS ONLY SELECTED PENDING ENTRIES
    ---------------------------------------- */
    foreach ($selectedRows as $row) {

        $entryId  = (int) $row['id'];
        $leaveDate = $row['leave_date'];
        $leaveType = $row['leave_type'];
        $availment = (float) $row['availment'];
        $creditDeducted = 0;

        // Approved holidays must not deduct leave credits.
        $schedStmt = $conn->prepare("
            SELECT schedule_code
            FROM scheduler_days
            WHERE user_id = ?
              AND work_date = ?
            LIMIT 1
        ");

        $schedStmt->bind_param("is", $targetUserId, $leaveDate);
        $schedStmt->execute();

        $sched = $schedStmt->get_result()->fetch_assoc();
        $schedStmt->close();

        $scheduleCode = strtoupper($sched['schedule_code'] ?? '');

        $isHoliday = in_array($scheduleCode, ['RH', 'SH'], true);

        $column = $columnMap[$leaveType] ?? null;

        /*
         * No applicable balance column:
         * approve the entry but leave balances unchanged.
         *
         * Holiday:
         * approve the entry but do not deduct credits.
         */
        if (!$isHoliday && $column !== null) {

            $available = (float) $balances[$column];

            if ($available < $availment) {
                // Preserve the previous behavior:
                // approve, but do not partially deduct.
                $hasUnpaid = true;
            } else {

                // Column name comes only from the fixed allowlist above.
                $deductStmt = $conn->prepare("
                    UPDATE users
                    SET `$column` = `$column` - ?
                    WHERE id = ?
                ");

                $deductStmt->bind_param(
                    "di",
                    $availment,
                    $targetUserId
                );

                $deductStmt->execute();

                if ($deductStmt->affected_rows !== 1) {
                    $deductStmt->close();
                    throw new Exception("Failed to deduct leave credits.");
                }

                $deductStmt->close();

                $balances[$column] -= $availment;
                $creditDeducted = 1;
            }
        } elseif ($column === null) {
            // For example, TOIL has no mapped balance column.
            // Keep the balance unchanged and retain unpaid classification.
            $hasUnpaid = true;
        }

        // Mark ONLY this child entry as approved.
        $approveEntry = $conn->prepare("
    UPDATE leave_request_dates
    SET status = 'Approved',
        credit_deducted = ?
    WHERE id = ?
      AND leave_request_id = ?
      AND status = 'Pending'
");

        $approveEntry->bind_param(
            "iii",
            $creditDeducted,
            $entryId,
            $requestId
        );

        $approveEntry->execute();

        if ($approveEntry->affected_rows !== 1) {
            $approveEntry->close();

            throw new Exception(
                "A selected entry could not be approved. No changes were saved."
            );
        }

        $approveEntry->close();
    }


    /* ----------------------------------------
   6B. REJECT ALL REMAINING PENDING ENTRIES
       THAT WERE NOT SELECTED FOR APPROVAL
---------------------------------------- */

    $rejectRemaining = $conn->prepare("
    UPDATE leave_request_dates
    SET status = 'Rejected'
    WHERE leave_request_id = ?
      AND status = 'Pending'
");

    $rejectRemaining->bind_param("i", $requestId);
    $rejectRemaining->execute();
    $automaticallyRejectedCount = $rejectRemaining->affected_rows;
    $rejectRemaining->close();


    /* ----------------------------------------
       7. CALCULATE PARENT REQUEST STATUS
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
    $rejectedCount = (int) ($counts['rejected_count'] ?? 0);

    if ($pendingCount > 0) {
        // More entries still need a decision.
        $parentStatus = 'Pending';
    } elseif ($approvedCount > 0) {
        // Includes requests containing both approved and rejected dates.
        $parentStatus = 'Approved';
    } else {
        $parentStatus = 'Rejected';
    }

    /*
     * Parent payment status is request-level, not entry-level.
     * This retains the existing schema and behavior.
     */
    $paymentStatus = $hasUnpaid ? 'Unpaid' : 'Paid';

    $updateParent = $conn->prepare("
        UPDATE leave_requests
        SET status = ?,
            checked_by = ?,
            checked_by_role = ?,
            leave_payment_status = ?,
            updated_at = NOW()
        WHERE id = ?
    ");

    $updateParent->bind_param(
        "sissi",
        $parentStatus,
        $userId,
        $userRole,
        $paymentStatus,
        $requestId
    );

    $updateParent->execute();
    $updateParent->close();

    $conn->commit();

    echo json_encode([
        "status" => "success",
        "message" => "Selected leave entries approved successfully.",
        "parent_status" => $parentStatus,
        "approved_count" => count($selectedRows),
        "pending_count" => $pendingCount,
        "rejected_count" => $rejectedCount
    ]);
} catch (Throwable $e) {

    $conn->rollback();

    echo json_encode([
        "status" => "error",
        "message" => $e->getMessage()
    ]);
}
