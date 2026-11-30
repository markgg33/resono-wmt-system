<?php

session_start();
require '../connection_db.php';

header('Content-Type: application/json');

$userId    = (int)($_SESSION['user_id'] ?? 0);
$requestId = (int)($_GET['amendment_id'] ?? $_GET['leave_id'] ?? 0);

if (!$userId) {
    echo json_encode([
        "status" => "error",
        "message" => "Unauthorized"
    ]);
    exit;
}

/*
|--------------------------------------------------------------------------
| 1. Get current user's role
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT LOWER(TRIM(role)) AS role
    FROM users
    WHERE id = ?
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$currentUser = $stmt->get_result()->fetch_assoc();
$stmt->close();

$currentUserRole = strtolower(trim($currentUser['role'] ?? ''));

/*
|--------------------------------------------------------------------------
| 2. Determine the ORIGINAL REQUESTER'S role
|--------------------------------------------------------------------------
*/

$requesterRole = $currentUserRole;
$savedRecipientId = 0;

if ($requestId > 0) {

    $stmt = $conn->prepare("
        SELECT
            da.recipient_id,
            LOWER(TRIM(u.role)) AS requester_role
        FROM dtr_amendments da
        INNER JOIN users u ON da.user_id = u.id
        WHERE da.id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $requestId);
    $stmt->execute();

    $amendment = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if ($amendment) {
        $savedRecipientId = (int)($amendment['recipient_id'] ?? 0);
        $requesterRole = strtolower(trim($amendment['requester_role'] ?? ''));
    }
}

/*
|--------------------------------------------------------------------------
| 3. Determine allowed recipient roles
|--------------------------------------------------------------------------
*/

switch ($requesterRole) {

    case 'user':

        $allowedRoles = [
            'admin',
            'executive',
            'hr',
            'supervisor',
            'manager-supervisor'
        ];

        break;

    case 'admin':
    case 'hr':
    case 'executive':

        $allowedRoles = [
            'admin',
            'executive',
            'hr'
        ];

        break;

    case 'supervisor':

        $allowedRoles = [
            'admin',
            'executive',
            'hr',
            'manager-supervisor'
        ];

        break;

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

/* ------------------------------------------
   4. Load allowed recipients
------------------------------------------- */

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
        AND id != ?
    ";

    $types .= str_repeat('s', count($allowedRoles)) . 'i';
    $params = array_merge($params, $allowedRoles, [$userId]);
}

if ($savedRecipientId > 0) {
    $recipientConditions[] = 'id = ?';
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
        ORDER BY LOWER(TRIM(role)), first_name
    ";

    $stmt = $conn->prepare($sql);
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


/* ------------------------------------------
   5. Return response
------------------------------------------- */

echo json_encode([
    "status" => "success",
    "recipients" => $recipients,
    "user_role" => $currentUserRole,
    "requester_role" => $requesterRole,
    "saved_recipient_id" => $savedRecipientId
]);

$conn->close();
