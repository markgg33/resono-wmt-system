
<?php

session_start();
require '../connection_db.php';

header('Content-Type: application/json');

$userId   = (int) ($_SESSION['user_id'] ?? 0);
$userRole = strtolower($_SESSION['role'] ?? '');

$data = json_decode(file_get_contents("php://input"), true) ?? [];
$requestId = (int) ($data['request_id'] ?? 0);

if (!$userId || !$requestId) {
    echo json_encode([
        "status" => "error",
        "message" => "Invalid request."
    ]);
    exit;
}

$conn->begin_transaction();

try {

    /* ----------------------------------------
       1. FETCH AND LOCK REQUEST
    ---------------------------------------- */
    $stmt = $conn->prepare("
        SELECT user_id, status
        FROM leave_requests
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->bind_param("i", $requestId);
    $stmt->execute();

    $leave = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$leave) {
        throw new Exception("Leave request not found.");
    }

    if ($leave['status'] === 'Cancelled') {
        throw new Exception("This leave request is already cancelled.");
    }

    $targetUserId = (int) $leave['user_id'];
    $isOwner = ($targetUserId === $userId);

    $isAdminLike = in_array(
        $userRole,
        ['admin', 'hr', 'executive', 'supervisor', 'manager-supervisor'],
        true
    );

    if (!$isOwner && !$isAdminLike) {
        throw new Exception("Forbidden.");
    }

    /* ----------------------------------------
       2. LOCK ONLY ENTRIES THAT DEDUCTED CREDITS (REVISED stmt SQL)
    ---------------------------------------- */
    $stmt = $conn->prepare("
        SELECT
    id,
    leave_type,
    availment,
    credit_deducted_amount
FROM leave_request_dates
WHERE leave_request_id = ?
  AND status = 'Approved'
  AND credit_deducted = 1
FOR UPDATE
    ");

    $stmt->bind_param("i", $requestId);
    $stmt->execute();

    $result = $stmt->get_result();
    $restoreRows = [];

    while ($row = $result->fetch_assoc()) {
        $restoreRows[] = $row;
    }

    $stmt->close();

    /* ----------------------------------------
       3. RESTORE ONLY ACTUAL DEDUCTIONS
    ---------------------------------------- */
    $columnMap = [
        'Vacation Leave'      => 'vacation_leave',
        'Sick Leave'          => 'sick_leave',
        'Emergency Leave'     => 'emergency_leave',
        'Compassionate Leave' => 'compassionate_leave'
    ];

    foreach ($restoreRows as $row) {

        /*$entryId = (int) $row['id'];
        $availment = (float) $row['availment'];
        $column = $columnMap[$row['leave_type']] ?? null;*/

        $entryId = (int) $row['id'];
        $availment = (float) $row['availment'];
        $deductedAmount = (float) ($row['credit_deducted_amount'] ?? 0);

        $column = $columnMap[$row['leave_type']] ?? null;

        // Backward compatibility for older records that predate
        // credit_deducted_amount and have a zero amount recorded.
        $restoreAmount = $deductedAmount > 0
            ? $deductedAmount
            : $availment;

        if (!$column) {
            continue;
        }

        // Restore the credits deducted for this specific entry.
        $upd = $conn->prepare("
            UPDATE users
            SET `$column` = `$column` + ?
            WHERE id = ?
        ");

        $upd->bind_param("di", $restoreAmount, $targetUserId);
        $upd->execute();

        if ($upd->affected_rows !== 1) {
            $upd->close();

            throw new Exception(
                "Could not restore leave credits for entry ID {$entryId}."
            );
        }

        $upd->close();

        // Clear the flag so the same credits cannot be restored twice.
        $flagStmt = $conn->prepare("
UPDATE leave_request_dates
SET credit_deducted = 0,
    credit_deducted_amount = 0.00
WHERE id = ?
  AND leave_request_id = ?
  AND credit_deducted = 1
        ");

        $flagStmt->bind_param("ii", $entryId, $requestId);
        $flagStmt->execute();

        if ($flagStmt->affected_rows !== 1) {
            $flagStmt->close();

            throw new Exception(
                "Could not update the credit restoration record."
            );
        }

        $flagStmt->close();
    }

    /* ----------------------------------------
       4. CANCEL PARENT REQUEST
    ---------------------------------------- */
    $stmt = $conn->prepare("
        UPDATE leave_requests
        SET status = 'Cancelled',
            updated_at = NOW()
        WHERE id = ?
    ");

    $stmt->bind_param("i", $requestId);
    $stmt->execute();
    $stmt->close();

    $conn->commit();

    echo json_encode([
        "status" => "success",
        "message" => "Leave request cancelled successfully.",
        "restored_entries" => count($restoreRows)
    ]);
} catch (Throwable $e) {

    $conn->rollback();

    echo json_encode([
        "status" => "error",
        "message" => $e->getMessage()
    ]);
}
