
<?php
session_start();
require '../connection_db.php';

header('Content-Type: application/json');

$userId = (int)($_SESSION['user_id'] ?? 0);
$requestId = (int)($_GET['leave_id'] ?? 0);

if (!$userId) {
    http_response_code(401);
    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized.'
    ]);
    exit;
}

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Get current user's role
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare("
        SELECT LOWER(TRIM(role)) AS role
        FROM users
        WHERE id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        throw new Exception('Failed to prepare current user query.');
    }

    $stmt->bind_param("i", $userId);
    $stmt->execute();

    $currentUser = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$currentUser) {
        throw new Exception('Current user account not found.');
    }

    $currentUserRole = strtolower(trim($currentUser['role'] ?? ''));

    /*
    |--------------------------------------------------------------------------
    | 2. Determine original employee's role and saved recipient
    |--------------------------------------------------------------------------
    */

    $requesterRole = $currentUserRole;
    $savedRecipientId = 0;

    if ($requestId > 0) {

        $stmt = $conn->prepare("
            SELECT
                lr.recipient_id,
                LOWER(TRIM(u.role)) AS requester_role
            FROM leave_requests lr
            INNER JOIN users u ON lr.user_id = u.id
            WHERE lr.id = ?
            LIMIT 1
        ");

        if (!$stmt) {
            throw new Exception('Failed to prepare leave request lookup.');
        }

        $stmt->bind_param("i", $requestId);
        $stmt->execute();

        $leaveRequest = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if ($leaveRequest) {

            $savedRecipientId = (int)(
                $leaveRequest['recipient_id'] ?? 0
            );

            $requesterRole = strtolower(trim(
                $leaveRequest['requester_role'] ?? ''
            ));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Determine allowed recipient roles
    |--------------------------------------------------------------------------
    */

    switch ($requesterRole) {

        // REGULAR USER
        case 'user':

            $allowedRoles = [
                'admin',
                'executive',
                'hr',
                'supervisor',
                'manager-supervisor'
            ];

            break;

        // ADMIN / HR / EXECUTIVE
        case 'admin':
        case 'hr':
        case 'executive':

            $allowedRoles = [
                'admin',
                'executive',
                'hr'
            ];

            break;

        // SUPERVISOR
        case 'supervisor':

            $allowedRoles = [
                'admin',
                'executive',
                'hr',
                'manager-supervisor'
            ];

            break;

        // MANAGER-SUPERVISOR
        case 'manager-supervisor':

            $allowedRoles = [
                'admin',
                'executive',
                'hr',
                'manager-supervisor'
            ];

            break;

        default:

            $allowedRoles = [];

            break;
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Load allowed recipients
    |--------------------------------------------------------------------------
    */

    $recipients = [];

    $recipientConditions = [];
    $params = [];
    $types = '';

    if (!empty($allowedRoles)) {

        $placeholders = implode(
            ',',
            array_fill(0, count($allowedRoles), '?')
        );

        $recipientConditions[] = "
            LOWER(TRIM(role)) IN ($placeholders)
            AND id <> ?
        ";

        $types .= str_repeat('s', count($allowedRoles)) . 'i';

        $params = array_merge(
            $params,
            $allowedRoles,
            [$userId]
        );
    }

    // Preserve the previously selected recipient when editing.
    if ($savedRecipientId > 0) {

        $recipientConditions[] = "id = ?";

        $types .= 'i';

        $params[] = $savedRecipientId;
    }

    if (!empty($recipientConditions)) {

        $sql = "
            SELECT
                id,
                LOWER(TRIM(role)) AS role,
                CONCAT(first_name, ' ', last_name) AS username
            FROM users
            WHERE (" . implode(') OR (', $recipientConditions) . ")
            ORDER BY
                FIELD(
                    LOWER(TRIM(role)),
                    'admin',
                    'executive',
                    'hr',
                    'manager-supervisor',
                    'supervisor'
                ),
                first_name ASC
        ";

        $stmt = $conn->prepare($sql);

        if (!$stmt) {
            throw new Exception('Failed to prepare recipient query.');
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();

        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {

            $recipients[] = [
                'id' => (int)$row['id'],
                'role' => $row['role'],
                'username' => $row['username']
            ];
        }

        $stmt->close();
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Return response
    |--------------------------------------------------------------------------
    */

    echo json_encode([
        'status' => 'success',
        'recipients' => $recipients,
        'user_role' => $currentUserRole,
        'requester_role' => $requesterRole,
        'saved_recipient_id' => $savedRecipientId
    ]);
} catch (Throwable $e) {

    http_response_code(500);

    error_log('Leave recipient query error: ' . $e->getMessage());

    echo json_encode([
        'status' => 'error',
        'message' => 'Failed to load leave request recipients.'
    ]);
}

$conn->close();
?>
