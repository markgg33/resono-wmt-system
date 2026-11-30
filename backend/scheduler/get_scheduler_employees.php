<?php
// backend/scheduler/get_scheduler_employees.php

session_start();
require_once "../connection_db.php";
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    echo json_encode([
        "success" => false,
        "message" => "Unauthorized."
    ]);
    exit;
}

$role = $_SESSION['role'];
$userId = (int) $_SESSION['user_id'];
$departmentId = $_GET['department_id'] ?? '';

$authorizedRoles = ['admin', 'executive', 'hr', 'supervisor', 'manager-supervisor'];

if (!in_array($role, $authorizedRoles, true)) {
    echo json_encode([
        "success" => false,
        "message" => "Unauthorized."
    ]);
    exit;
}

// Get departments this user is allowed to access.
$allowedDepartments = [];

if (in_array($role, ['admin', 'executive', 'hr', 'manager-supervisor'], true)) {
    $result = $conn->query("SELECT id FROM departments");

    while ($row = $result->fetch_assoc()) {
        $allowedDepartments[] = (int) $row['id'];
    }
} else {
    $stmt = $conn->prepare("
        SELECT department_id
        FROM user_departments
        WHERE user_id = ?
    ");

    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $allowedDepartments[] = (int) $row['department_id'];
    }

    $stmt->close();
}

// Validate a selected department.
if ($departmentId !== '') {
    if (
        !ctype_digit((string) $departmentId) ||
        (int) $departmentId < 1 ||
        !in_array((int) $departmentId, $allowedDepartments, true)
    ) {
        echo json_encode([
            "success" => false,
            "message" => "Invalid or unauthorized department."
        ]);
        exit;
    }

    $departmentId = (int) $departmentId;
}

// Fetch active employees, including secondary department assignments.
$sql = "
    SELECT DISTINCT
        u.id,
        u.first_name,
        u.middle_name,
        u.last_name,
        u.employee_id
    FROM users u
    WHERE u.status = 'active'
";

$params = [];
$types = "";

// Supervisors can only see employees in their authorized departments.
if ($role === 'supervisor' || $role === 'manager-supervisor') {
    if (empty($allowedDepartments)) {
        $sql .= " AND 1 = 0";
    } else {
        $placeholders = implode(
            ',',
            array_fill(0, count($allowedDepartments), '?')
        );

        $sql .= "
            AND (
                EXISTS (
                    SELECT 1
                    FROM user_departments ud
                    WHERE ud.user_id = u.id
                      AND ud.department_id IN ($placeholders)
                )
                OR u.department_id IN ($placeholders)
            )
        ";

        $types .= str_repeat('i', count($allowedDepartments) * 2);
        $params = array_merge(
            $params,
            $allowedDepartments,
            $allowedDepartments
        );
    }
}

// Filter employees by the selected department, if any.
if ($departmentId !== '') {
    $sql .= "
        AND (
            EXISTS (
                SELECT 1
                FROM user_departments filter_ud
                WHERE filter_ud.user_id = u.id
                  AND filter_ud.department_id = ?
            )
            OR u.department_id = ?
        )
    ";

    $types .= "ii";
    $params[] = $departmentId;
    $params[] = $departmentId;
}

$sql .= " ORDER BY u.first_name ASC, u.last_name ASC";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    echo json_encode([
        "success" => false,
        "message" => "Failed to prepare employee query."
    ]);
    exit;
}

if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute();
$result = $stmt->get_result();

$employees = [];

while ($row = $result->fetch_assoc()) {
    $middle = trim($row['middle_name'] ?? '');

    $fullName = trim(
        $row['first_name'] . ' ' .
        ($middle !== '' ? $middle . ' ' : '') .
        $row['last_name']
    );

    $employees[] = [
        "id" => (int) $row['id'],
        "employee_id" => $row['employee_id'],
        "name" => $fullName
    ];
}

$stmt->close();
$conn->close();

echo json_encode([
    "success" => true,
    "employees" => $employees
]);