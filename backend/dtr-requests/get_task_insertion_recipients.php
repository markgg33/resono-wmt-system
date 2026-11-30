<?php
require '../connection_db.php';
session_start();

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode([]);
    exit;
}

$current_user_id = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| 1. Get the current user's role
|--------------------------------------------------------------------------
*/
$userStmt = $conn->prepare("
    SELECT LOWER(TRIM(role)) AS role
    FROM users
    WHERE id = ?
    LIMIT 1
");

$userStmt->bind_param("i", $current_user_id);
$userStmt->execute();

$userResult = $userStmt->get_result();
$currentUser = $userResult->fetch_assoc();
$userStmt->close();

if (!$currentUser) {
    echo json_encode([]);
    exit;
}

$currentRole = $currentUser['role'];

/*
|--------------------------------------------------------------------------
| 2. Determine allowed recipient roles
|--------------------------------------------------------------------------
*/
switch ($currentRole) {

    case 'user':
        // Regular users can send to all approver roles.
        $allowedRoles = [
            'admin',
            'hr',
            'executive',
            'supervisor',
            'manager-supervisor'
        ];
        break;

    case 'admin':
    case 'hr':
    case 'executive':
        // Admin, HR, and Executive can send to their own group.
        $allowedRoles = [
            'admin',
            'hr',
            'executive'
        ];
        break;

    case 'supervisor':
        // Supervisors can send to Admin, HR, Executive, and Manager-Supervisor.
        $allowedRoles = [
            'admin',
            'hr',
            'executive',
            'manager-supervisor'
        ];
        break;

    case 'manager-supervisor':
        // Manager-Supervisors can send to Admin, HR, Executive, and Manager-Supervisor.
        $allowedRoles = [
            'admin',
            'hr',
            'executive',
            'manager-supervisor'
        ];
        break;

    default:
        echo json_encode([]);
        exit;
}

/*
|--------------------------------------------------------------------------
| 3. Fetch active recipients, excluding the current user
|--------------------------------------------------------------------------
*/
$placeholders = implode(',', array_fill(0, count($allowedRoles), '?'));
$types = str_repeat('s', count($allowedRoles)) . 'i';

$query = "
    SELECT
        id,
        CONCAT(
            first_name,
            IF(
                middle_name IS NOT NULL AND middle_name != '',
                CONCAT(' ', LEFT(middle_name, 1), '.'),
                ''
            ),
            ' ',
            last_name
        ) AS full_name,
        LOWER(TRIM(role)) AS role
    FROM users
    WHERE LOWER(TRIM(role)) IN ($placeholders)
      AND id != ?
      AND status = 'active'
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

$stmt = $conn->prepare($query);

$params = array_merge($allowedRoles, [$current_user_id]);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$result = $stmt->get_result();

$recipients = [];

while ($row = $result->fetch_assoc()) {
    $recipients[] = $row;
}

echo json_encode($recipients);

$stmt->close();
$conn->close();
