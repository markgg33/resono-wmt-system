<?php

require_once "connection_db.php";

header('Content-Type: application/json');

// -------------------------------------------------
// Get JSON request
// -------------------------------------------------
$data = json_decode(file_get_contents("php://input"), true);

// -------------------------------------------------
// Validate user ID
// -------------------------------------------------
if (!isset($data['id']) || !is_numeric($data['id'])) {
    echo json_encode([
        "error" => "Invalid user ID."
    ]);
    exit;
}

$userId = intval($data['id']);

// -------------------------------------------------
// Default password
// -------------------------------------------------
$defaultPassword = "Resono!2026";

// -------------------------------------------------
// Hash password
// -------------------------------------------------
$hashedPassword = password_hash($defaultPassword, PASSWORD_DEFAULT);

// -------------------------------------------------
// Update user password
// -------------------------------------------------
$stmt = $conn->prepare("
    UPDATE users
    SET password = ?
    WHERE id = ?
");

$stmt->bind_param("si", $hashedPassword, $userId);

// -------------------------------------------------
// Execute
// -------------------------------------------------
if ($stmt->execute()) {

    if ($stmt->affected_rows > 0) {

        echo json_encode([
            "success" => "Password has been reset successfully."
        ]);
    } else {

        echo json_encode([
            "error" => "User not found."
        ]);
    }
} else {

    echo json_encode([
        "error" => "Failed to reset password."
    ]);
}

$stmt->close();
$conn->close();
