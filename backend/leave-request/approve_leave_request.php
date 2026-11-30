
<?php

session_start();
require '../connection_db.php';

header('Content-Type: application/json');

$userId   = (int) ($_SESSION['user_id'] ?? 0);
$userRole = strtolower(trim($_SESSION['role'] ?? ''));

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
        throw new Exception(
            "This leave request is no longer approvable."
        );
    }

    $targetUserId = (int) $req['user_id'];

    /* ----------------------------------------
       2. PREVENT SELF-APPROVAL
    ---------------------------------------- */

    if (
        $targetUserId === $userId &&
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

    if (in_array($userRole, ['supervisor', 'manager-supervisor'], true)) {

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

        $sameDepartment =
            $chk->get_result()->num_rows > 0;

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

    if (count($selectedRows) !== count($selectedIds)) {
        throw new Exception(
            "One or more selected leave entries do not belong to this request."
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
       5. LOCK EMPLOYEE LEAVE BALANCES
    ---------------------------------------- */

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

    /*
     * Process whole-day entries before half-day entries
     * of the same leave type.
     *
     * Example:
     * Whole-day SL gets the remaining 0.5 SL credit
     * before a separate half-day SL entry is processed.
     */
    usort($selectedRows, function ($a, $b) {

        $typeComparison = strcmp(
            $a['leave_type'],
            $b['leave_type']
        );

        if ($typeComparison !== 0) {
            return $typeComparison;
        }

        $availmentComparison =
            (float) $b['availment'] <=> (float) $a['availment'];

        if ($availmentComparison !== 0) {
            return $availmentComparison;
        }

        $dateComparison = strcmp(
            $a['leave_date'],
            $b['leave_date']
        );

        if ($dateComparison !== 0) {
            return $dateComparison;
        }

        return (int) $a['id'] <=> (int) $b['id'];
    });

    /* ----------------------------------------
       6. PROCESS SELECTED ENTRIES
    ---------------------------------------- */

    foreach ($selectedRows as $row) {

        $entryId = (int) $row['id'];
        $leaveDate = $row['leave_date'];
        $leaveType = $row['leave_type'];
        $availment = round((float) $row['availment'], 2);

        $creditDeducted = 0;
        $creditDeductedAmount = 0.00;
        $entryPaymentStatus = 'Paid';

        if ($availment <= 0) {
            throw new Exception(
                "Invalid leave availment for entry ID {$entryId}."
            );
        }

        /* Check whether the date is a regular holiday. */

        $schedStmt = $conn->prepare("
            SELECT schedule_code
            FROM scheduler_days
            WHERE user_id = ?
              AND work_date = ?
            LIMIT 1
        ");

        $schedStmt->bind_param(
            "is",
            $targetUserId,
            $leaveDate
        );

        $schedStmt->execute();

        $sched = $schedStmt->get_result()->fetch_assoc();
        $schedStmt->close();

        $scheduleCode = strtoupper(
            trim($sched['schedule_code'] ?? '')
        );

        $isHoliday = ($scheduleCode === 'RH');

        $column = $columnMap[$leaveType] ?? null;

        if ($isHoliday) {

            // Regular holiday: no leave credits deducted.
            $entryPaymentStatus = 'Paid';
        } elseif ($column === null) {

            // Preserve existing TOIL behavior.
            $entryPaymentStatus = 'Unpaid';
        } else {

            $available = max(
                0.00,
                round((float) $balances[$column], 2)
            );

            /*
             * Deduct only the amount available, up to
             * the requested availment.
             */
            $deduction = min($available, $availment);

            $deduction = round($deduction, 2);

            if ($deduction > 0) {

                // Column name comes from the fixed allowlist.
                $deductStmt = $conn->prepare("
                    UPDATE users
                    SET `$column` = `$column` - ?
                    WHERE id = ?
                ");

                $deductStmt->bind_param(
                    "di",
                    $deduction,
                    $targetUserId
                );

                $deductStmt->execute();

                if ($deductStmt->affected_rows !== 1) {
                    $deductStmt->close();

                    throw new Exception(
                        "Failed to deduct leave credits for entry ID {$entryId}."
                    );
                }

                $deductStmt->close();

                $balances[$column] = round(
                    $available - $deduction,
                    2
                );

                $creditDeducted = 1;
                $creditDeductedAmount = $deduction;
            }

            if ($deduction >= $availment) {

                $entryPaymentStatus = 'Paid';
            } elseif (
                abs($availment - 1.00) < 0.001 &&
                abs($deduction - 0.50) < 0.001
            ) {

                $entryPaymentStatus = 'Half-day Paid | Half-day Unpaid';
            } else {

                $entryPaymentStatus = 'Unpaid';
            }
        }

        /* Update this individual approved entry. */

        $approveEntry = $conn->prepare("
            UPDATE leave_request_dates
            SET status = 'Approved',
                credit_deducted = ?,
                credit_deducted_amount = ?,
                leave_payment_status = ?
            WHERE id = ?
              AND leave_request_id = ?
              AND status = 'Pending'
        ");

        $approveEntry->bind_param(
            "idsii",
            $creditDeducted,
            $creditDeductedAmount,
            $entryPaymentStatus,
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
       6B. REJECT REMAINING PENDING ENTRIES
       Preserve existing behavior
    ---------------------------------------- */

    $rejectRemaining = $conn->prepare("
        UPDATE leave_request_dates
        SET status = 'Rejected'
        WHERE leave_request_id = ?
          AND status = 'Pending'
    ");

    $rejectRemaining->bind_param("i", $requestId);
    $rejectRemaining->execute();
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

    $pendingCount = (int) ($counts['pending_count'] ?? 0);
    $approvedCount = (int) ($counts['approved_count'] ?? 0);
    $rejectedCount = (int) ($counts['rejected_count'] ?? 0);

    if ($pendingCount > 0) {
        $parentStatus = 'Pending';
    } elseif ($approvedCount > 0) {
        $parentStatus = 'Approved';
    } else {
        $parentStatus = 'Rejected';
    }



    /*
 * Calculate the overall display payment status using
 * all individually approved leave dates.
 *
 * Priority:
 * 1. Half-day Paid | Half-day Unpaid
 * 2. Mixed (Paid + Unpaid)
 * 3. Unpaid
 * 4. Paid
 */

    $paymentStmt = $conn->prepare("
    SELECT
        COUNT(*) AS approved_count,

        SUM(
            CASE
                WHEN leave_payment_status = 'Paid' THEN 1
                ELSE 0
            END
        ) AS paid_count,

        SUM(
            CASE
                WHEN leave_payment_status = 'Unpaid'
                     OR leave_payment_status IS NULL
                THEN 1
                ELSE 0
            END
        ) AS unpaid_count,

        SUM(
            CASE
                WHEN leave_payment_status =
                     'Half-day Paid | Half-day Unpaid'
                THEN 1
                ELSE 0
            END
        ) AS half_day_mixed_count

    FROM leave_request_dates
    WHERE leave_request_id = ?
      AND status = 'Approved'
");

    $paymentStmt->bind_param("i", $requestId);
    $paymentStmt->execute();

    $paymentRow = $paymentStmt->get_result()->fetch_assoc();
    $paymentStmt->close();

    $approvedPaymentCount = (int) ($paymentRow['approved_count'] ?? 0);
    $paidCount = (int) ($paymentRow['paid_count'] ?? 0);
    $unpaidCount = (int) ($paymentRow['unpaid_count'] ?? 0);
    $halfDayMixedCount = (int) ($paymentRow['half_day_mixed_count'] ?? 0);

    if ($approvedPaymentCount === 0) {

        $displayPaymentStatus = null;
    } elseif ($halfDayMixedCount > 0) {

        $displayPaymentStatus = 'Half-day Paid | Half-day Unpaid';
    } elseif ($paidCount > 0 && $unpaidCount > 0) {

        $displayPaymentStatus = 'Mixed';
    } elseif ($unpaidCount > 0) {

        $displayPaymentStatus = 'Unpaid';
    } else {

        $displayPaymentStatus = 'Paid';
    }

    /*
 * Keep the database parent column compatible with its
 * existing Paid/Unpaid enum.
 *
 * The detailed display status is calculated from child
 * entries by get_leave_requests.php.
 */
    $paymentStatus = (
        $displayPaymentStatus === 'Paid'
    ) ? 'Paid' : 'Unpaid';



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
        "payment_status" => $paymentStatus,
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
