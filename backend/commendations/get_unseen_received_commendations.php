<?php
session_start();
require_once "../connection_db.php";
header('Content-Type: application/json');

$userId = $_SESSION['user_id'] ?? 0;
if ($userId <= 0) {
  http_response_code(401);
  echo json_encode(["status" => "error", "message" => "Not logged in"]);
  exit;
}

/*$sql = "
SELECT
  c.id,
  c.request_code,
  c.type,
  c.points,
  c.reason,
  c.remarks,
  c.created_at,
  c.checked_at,
  CONCAT(f.first_name,' ',f.last_name) AS nominator_name,
  v.name AS value_name
FROM commendations c
JOIN users f ON f.id = c.from_user_id
JOIN values_list v ON v.id = c.value_id
WHERE c.to_user_id = ?
  AND c.status = 'approved'
  AND c.seen_at IS NULL
ORDER BY COALESCE(c.checked_at, c.created_at) ASC, c.id ASC
LIMIT 50
";*/

$sql = "
SELECT
    c.id,
    c.request_code,
    c.type,
    c.points,
    c.reason,
    c.remarks,
    c.created_at,
    c.checked_at,

    CASE
        WHEN c.sender_type = 'external' THEN
            CONCAT(
                '[EXTERNAL] ',
                COALESCE(NULLIF(c.external_name, ''), 'Unknown'),
                ' (',
                COALESCE(NULLIF(c.external_email, ''), 'No email'),
                ')'
            )
        ELSE
            COALESCE(
                NULLIF(TRIM(CONCAT(f.first_name, ' ', f.last_name)), ''),
                'Unknown Nominator'
            )
    END AS nominator_name,

    CASE
        WHEN c.checked_by IS NOT NULL THEN
            COALESCE(
                NULLIF(TRIM(CONCAT(a.first_name, ' ', a.last_name)), ''),
                'Unknown Approver'
            )
        ELSE
            'Unknown Approver'
    END AS approver_name,

    v.name AS value_name

FROM commendations c

INNER JOIN (
    SELECT
        COALESCE(request_code, CONCAT('LEGACY-', id)) AS request_key,
        MIN(id) AS representative_id,
        MIN(COALESCE(checked_at, created_at)) AS sort_date
    FROM commendations
    WHERE to_user_id = ?
      AND status = 'approved'
      AND seen_at IS NULL
    GROUP BY COALESCE(request_code, CONCAT('LEGACY-', id))
) grouped
    ON c.id = grouped.representative_id

LEFT JOIN users f
    ON f.id = c.from_user_id

LEFT JOIN users a
    ON a.id = c.checked_by

INNER JOIN values_list v
    ON v.id = c.value_id

ORDER BY grouped.sort_date ASC, c.id ASC
LIMIT 50
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $userId);
$stmt->execute();
$res = $stmt->get_result();

$data = [];
while ($r = $res->fetch_assoc()) $data[] = $r;

echo json_encode(["status" => "success", "data" => $data]);
