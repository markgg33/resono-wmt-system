<?php

session_start();

require '../connection_db.php';

header('Content-Type: application/json');

$userId   = $_SESSION['user_id'] ?? null;
$userRole = $_SESSION['role'] ?? null;


/*
|--------------------------------------------------------------------------
| BASIC HELPERS
|--------------------------------------------------------------------------
*/

function normalizeTime(?string $t): ?string
{
    if ($t === null) {
        return null;
    }

    $t = trim($t);

    if ($t === '' || $t === '--') {
        return null;
    }

    if (preg_match('/^\d{2}:\d{2}$/', $t)) {
        return $t . ':00';
    }

    if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $t)) {
        return $t;
    }

    return null;
}


function getDescription(mysqli $conn, int $descId): string
{
    static $descCache = [];

    if (isset($descCache[$descId])) {
        return $descCache[$descId];
    }

    $stmt = $conn->prepare("
        SELECT description
        FROM task_descriptions
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $descId);
    $stmt->execute();

    $res = $stmt->get_result();

    $desc = $res->fetch_assoc()['description'] ?? '';

    $stmt->close();

    $descCache[$descId] = $desc;

    return $desc;
}


function isEndShift(
    mysqli $conn,
    ?int $taskDescriptionId
): bool {

    if (!$taskDescriptionId) {
        return false;
    }

    $description = strtolower(
        getDescription(
            $conn,
            $taskDescriptionId
        )
    );

    return strpos($description, 'end shift') !== false;
}


/*
|--------------------------------------------------------------------------
| MIDNIGHT-AWARE DATETIME
|--------------------------------------------------------------------------
|
| Converts a task's date/time into a comparable DateTime.
|
*/

function makeStartDateTime(
    string $date,
    ?string $time
): ?DateTime {

    if (!$time || !$date) {
        return null;
    }

    try {
        return new DateTime(
            $date . ' ' . $time
        );
    } catch (Throwable $e) {
        return null;
    }
}


function makeEndDateTime(
    string $date,
    ?string $startTime,
    ?string $endTime
): ?DateTime {

    if (
        !$date ||
        !$startTime ||
        !$endTime
    ) {
        return null;
    }

    try {

        $start = new DateTime(
            $date . ' ' . $startTime
        );

        $end = new DateTime(
            $date . ' ' . $endTime
        );

        /*
        |--------------------------------------------------------------------------
        | Midnight crossing
        |--------------------------------------------------------------------------
        */

        if ($end < $start) {
            $end->modify('+1 day');
        }

        return $end;
    } catch (Throwable $e) {

        return null;
    }
}


/*
|--------------------------------------------------------------------------
| DURATION
|--------------------------------------------------------------------------
*/

/*function recompute_duration_overnight(
    mysqli $conn,
    string $table,
    int $id
): void {

    $sql = "
        UPDATE {$table}
        SET total_duration = SEC_TO_TIME(
            TIMESTAMPDIFF(
                SECOND,
                CONCAT(date, ' ', start_time),
                CONCAT(
                    DATE_ADD(
                        date,
                        INTERVAL (end_time < start_time) DAY
                    ),
                    ' ',
                    end_time
                )
            )
        )
        WHERE id = ?
    ";

    $stmt = $conn->prepare($sql);

    $stmt->bind_param(
        "i",
        $id
    );

    if (!$stmt->execute()) {
        throw new Exception(
            "Unable to recompute duration: " .
            $stmt->error
        );
    }

    $stmt->close();
}*/


function recompute_duration_overnight(
    mysqli $conn,
    string $table,
    int $id
): void {

    $sql = "
        UPDATE {$table}
        SET total_duration = SEC_TO_TIME(
            GREATEST(
                0,
                TIMESTAMPDIFF(
                    SECOND,
                    CONCAT(date, ' ', start_time),
                    CONCAT(
                        COALESCE(
                            NULLIF(end_date, '0000-00-00'),
                            DATE_ADD(
                                date,
                                INTERVAL (end_time < start_time) DAY
                            )
                        ),
                        ' ',
                        end_time
                    )
                )
            )
        )
        WHERE id = ?
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id);

    if (!$stmt->execute()) {
        throw new Exception(
            "Unable to recompute duration: " . $stmt->error
        );
    }

    $stmt->close();
}



/*
|--------------------------------------------------------------------------
| WORK DATE / END DATE
|--------------------------------------------------------------------------
|
| Preserve existing work_date.
|
*/

function recompute_work_date_and_end_date(
    mysqli $conn,
    string $table,
    int $id
): void {

    $stmt = $conn->prepare("
        SELECT
            date,
            work_date,
            call_time,
            start_time,
            end_time
        FROM {$table}
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param(
        "i",
        $id
    );

    $stmt->execute();

    $row =
        $stmt
        ->get_result()
        ->fetch_assoc();

    $stmt->close();

    if (!$row) {
        return;
    }

    $calendarDate =
        trim(
            (string)($row['date'] ?? '')
        );

    if ($calendarDate === '') {
        return;
    }

    $startTime =
        normalizeTime(
            $row['start_time'] ?? null
        );

    $endTime =
        normalizeTime(
            $row['end_time'] ?? null
        );

    $callTime =
        normalizeTime(
            $row['call_time'] ?? null
        );


    /*
    |--------------------------------------------------------------------------
    | Preserve existing work_date
    |--------------------------------------------------------------------------
    */

    $workDate =
        !empty($row['work_date'])
        ? $row['work_date']
        : $calendarDate;


    /*
    |--------------------------------------------------------------------------
    | Legacy fallback
    |--------------------------------------------------------------------------
    */

    if (
        empty($row['work_date']) &&
        $callTime &&
        $startTime &&
        $startTime < $callTime
    ) {

        $dt =
            new DateTime(
                $calendarDate
            );

        $dt->modify('-1 day');

        $workDate =
            $dt->format('Y-m-d');
    }


    /*
    |--------------------------------------------------------------------------
    | End date
    |--------------------------------------------------------------------------
    */

    $endDate =
        $calendarDate;

    if (
        $startTime &&
        $endTime
    ) {

        $startTs =
            strtotime($startTime);

        $endTs =
            strtotime($endTime);

        if (
            $startTs !== false &&
            $endTs !== false &&
            $endTs < $startTs
        ) {

            $dt =
                new DateTime(
                    $calendarDate
                );

            $dt->modify('+1 day');

            $endDate =
                $dt->format('Y-m-d');
        }
    }


    $upd =
        $conn->prepare("
            UPDATE {$table}
            SET
                work_date = ?,
                end_date = ?
            WHERE id = ?
            LIMIT 1
        ");

    $upd->bind_param(
        "ssi",
        $workDate,
        $endDate,
        $id
    );

    if (!$upd->execute()) {

        throw new Exception(
            "Unable to update work/end date: " .
                $upd->error
        );
    }

    $upd->close();
}


/*
|--------------------------------------------------------------------------
| FIND LOG TABLE
|--------------------------------------------------------------------------
*/

function findLogTable(
    mysqli $conn,
    int $logId
): ?string {

    foreach (
        ['task_logs', 'task_logs_archive']
        as $table
    ) {

        $stmt =
            $conn->prepare("
                SELECT id
                FROM {$table}
                WHERE id = ?
                LIMIT 1
            ");

        $stmt->bind_param(
            "i",
            $logId
        );

        $stmt->execute();

        $res =
            $stmt->get_result();

        if (
            $res &&
            $res->num_rows > 0
        ) {

            $stmt->close();

            return $table;
        }

        $stmt->close();
    }

    return null;
}


/*
|--------------------------------------------------------------------------
| GET LOG
|--------------------------------------------------------------------------
*/

function getLog(
    mysqli $conn,
    string $table,
    int $logId
): ?array {

    $stmt =
        $conn->prepare("
            SELECT *
            FROM {$table}
            WHERE id = ?
            LIMIT 1
        ");

    $stmt->bind_param(
        "i",
        $logId
    );

    $stmt->execute();

    $row =
        $stmt
        ->get_result()
        ->fetch_assoc();

    $stmt->close();

    return $row ?: null;
}


/*
|--------------------------------------------------------------------------
| GET USER SHIFT TIMELINE
|--------------------------------------------------------------------------
|
| This is ONLY used to identify the immediate neighboring task.
|
| It does NOT mean that all rows will be modified.
|
*/

function getUserTimeline(
    mysqli $conn,
    int $userId,
    string $workDate
): array {

    $sql = "

        SELECT
            id,
            'task_logs' AS source_table,
            user_id,
            date,
            work_date,
            end_date,
            start_time,
            end_time,
            task_description_id,
            total_duration
        FROM task_logs
        WHERE user_id = ?
          AND work_date = ?

        UNION ALL

        SELECT
            id,
            'task_logs_archive' AS source_table,
            user_id,
            date,
            work_date,
            end_date,
            start_time,
            end_time,
            task_description_id,
            total_duration
        FROM task_logs_archive
        WHERE user_id = ?
          AND work_date = ?

    ";

    $stmt =
        $conn->prepare($sql);

    $stmt->bind_param(
        "isis",
        $userId,
        $workDate,
        $userId,
        $workDate
    );

    $stmt->execute();

    $result =
        $stmt->get_result();

    $rows = [];

    while (
        $row =
        $result->fetch_assoc()
    ) {

        $start =
            normalizeTime(
                $row['start_time'] ?? null
            );

        $row['_start_dt'] =
            makeStartDateTime(
                $row['date'],
                $start
            );

        $rows[] = $row;
    }

    $stmt->close();


    /*
    |--------------------------------------------------------------------------
    | Sort by actual start datetime
    |--------------------------------------------------------------------------
    */

    usort(
        $rows,
        function ($a, $b) {

            if (
                !$a['_start_dt'] &&
                !$b['_start_dt']
            ) {
                return 0;
            }

            if (!$a['_start_dt']) {
                return 1;
            }

            if (!$b['_start_dt']) {
                return -1;
            }

            if (
                $a['_start_dt']->getTimestamp() ===
                $b['_start_dt']->getTimestamp()
            ) {

                return ((int)$a['id']) <=>
                    ((int)$b['id']);
            }

            return
                $a['_start_dt']->getTimestamp() <=>
                $b['_start_dt']->getTimestamp();
        }
    );


    return $rows;
}


/*
|--------------------------------------------------------------------------
| FIND IMMEDIATE PREVIOUS TASK
|--------------------------------------------------------------------------
|
| IMPORTANT:
|
| This function only identifies ONE neighboring task.
| It does not modify anything.
|
*/

function findPreviousTask(
    array $timeline,
    string $targetTable,
    int $targetId,
    string $targetDate,
    string $targetStart
): ?array {

    $targetDateTime =
        makeStartDateTime(
            $targetDate,
            $targetStart
        );

    if (!$targetDateTime) {
        return null;
    }


    $previous = null;


    foreach ($timeline as $row) {

        if (
            $row['source_table'] ===
            $targetTable &&
            (int)$row['id'] ===
            $targetId
        ) {
            continue;
        }


        if (
            !$row['_start_dt']
        ) {
            continue;
        }


        if (
            $row['_start_dt']->getTimestamp() <
            $targetDateTime->getTimestamp()
        ) {

            if (
                $previous === null ||
                $row['_start_dt']->getTimestamp() >
                $previous['_start_dt']->getTimestamp()
            ) {

                $previous = $row;
            }
        }
    }


    return $previous;
}


/*
|--------------------------------------------------------------------------
| FIND IMMEDIATE NEXT TASK
|--------------------------------------------------------------------------
|
| Used ONLY for validation / confirmation.
|
| It is NEVER automatically modified.
|
*/

function findNextTask(
    array $timeline,
    string $targetTable,
    int $targetId,
    string $targetDate,
    string $targetStart
): ?array {

    $targetDateTime =
        makeStartDateTime(
            $targetDate,
            $targetStart
        );

    if (!$targetDateTime) {
        return null;
    }


    $next = null;


    foreach ($timeline as $row) {

        if (
            $row['source_table'] ===
            $targetTable &&
            (int)$row['id'] ===
            $targetId
        ) {
            continue;
        }


        if (
            !$row['_start_dt']
        ) {
            continue;
        }


        if (
            $row['_start_dt']->getTimestamp() >
            $targetDateTime->getTimestamp()
        ) {

            if (
                $next === null ||
                $row['_start_dt']->getTimestamp() <
                $next['_start_dt']->getTimestamp()
            ) {

                $next = $row;
            }
        }
    }


    return $next;
}


/*
|--------------------------------------------------------------------------
| BUILD PREVIEW
|--------------------------------------------------------------------------
|
| This determines ONLY what this amendment itself will modify.
|
*/

function buildAmendmentPreview(
    mysqli $conn,
    array $amendment,
    string $targetTable,
    array $target
): array {

    $logId =
        (int)$amendment['log_id'];

    $field =
        $amendment['field'];

    $newValue =
        trim(
            (string)$amendment['new_value']
        );


    $preview = [
        'requested_change' => null,
        'related_change'   => null,
        'warnings'         => []
    ];


    /*
    |--------------------------------------------------------------------------
    | START TIME
    |--------------------------------------------------------------------------
    */

    if ($field === 'start_time') {

        $parts =
            preg_split(
                '/\s+/',
                $newValue
            );


        $newDate = null;

        if (count($parts) >= 2) {

            $newDate =
                trim($parts[0]);

            $newStart =
                normalizeTime(
                    $parts[1]
                );
        } else {

            $newStart =
                normalizeTime(
                    $parts[0] ?? ''
                );
        }


        if (!$newStart) {

            throw new Exception(
                "Invalid start_time value."
            );
        }


        $effectiveDate =
            $newDate ?: $target['date'];


        $preview['requested_change'] = [
            'table' => $targetTable,
            'id' => $logId,
            'field' => 'start_time',
            'old_value' => $target['start_time'],
            'new_value' => $newStart,
            'description' =>
            getDescription(
                $conn,
                (int)$target['task_description_id']
            )
        ];


        /*
        |--------------------------------------------------------------------------
        | Get timeline
        |--------------------------------------------------------------------------
        */

        $workDate =
            !empty($target['work_date'])
            ? $target['work_date']
            : $target['date'];


        $timeline =
            getUserTimeline(
                $conn,
                (int)$target['user_id'],
                $workDate
            );


        /*
        |--------------------------------------------------------------------------
        | Find immediate previous task
        |--------------------------------------------------------------------------
        */

        $previous =
            findPreviousTask(
                $timeline,
                $targetTable,
                $logId,
                $effectiveDate,
                $newStart
            );


        if ($previous) {

            /*
            |--------------------------------------------------------------------------
            | Only the previous task's END is affected.
            |
            | Nothing after the requested task is changed.
            |--------------------------------------------------------------------------
            */

            if (
                !isEndShift(
                    $conn,
                    !empty($previous['task_description_id'])
                        ? (int)$previous['task_description_id']
                        : null
                )
            ) {

                $preview['related_change'] = [

                    'table' =>
                    $previous['source_table'],

                    'id' =>
                    (int)$previous['id'],

                    'field' =>
                    'end_time',

                    'old_value' =>
                    $previous['end_time'],

                    'new_value' =>
                    $newStart,

                    'description' =>
                    getDescription(
                        $conn,
                        (int)$previous['task_description_id']
                    ),

                    'reason' =>
                    'Immediate previous task boundary'
                ];
            }
        }


        /*
        |--------------------------------------------------------------------------
        | Find next task for validation ONLY
        |--------------------------------------------------------------------------
        */

        $next =
            findNextTask(
                $timeline,
                $targetTable,
                $logId,
                $effectiveDate,
                $newStart
            );


        if ($next) {

            $nextStart =
                normalizeTime(
                    $next['start_time']
                );


            if ($nextStart) {

                $newStartDt =
                    makeStartDateTime(
                        $effectiveDate,
                        $newStart
                    );

                $nextStartDt =
                    makeStartDateTime(
                        $next['date'],
                        $nextStart
                    );


                if (
                    $newStartDt &&
                    $nextStartDt &&
                    $nextStartDt <= $newStartDt
                ) {

                    $preview['warnings'][] =
                        "The amended start time occurs at or after the next task's start time. The next task will NOT be modified automatically.";
                }
            }
        }


        /*
    |--------------------------------------------------------------------------
    | END TIME
    |--------------------------------------------------------------------------
    */
    } elseif ($field === 'end_time') {

        $newEnd =
            normalizeTime(
                $newValue
            );


        if (!$newEnd) {

            throw new Exception(
                "Invalid end_time value."
            );
        }


        $preview['requested_change'] = [

            'table' =>
            $targetTable,

            'id' =>
            $logId,

            'field' =>
            'end_time',

            'old_value' =>
            $target['end_time'],

            'new_value' =>
            $newEnd,

            'description' =>
            getDescription(
                $conn,
                (int)$target['task_description_id']
            )
        ];


        /*
        |--------------------------------------------------------------------------
        | Validate next task ONLY.
        |
        | Do NOT change it.
        |--------------------------------------------------------------------------
        */

        $workDate =
            !empty($target['work_date'])
            ? $target['work_date']
            : $target['date'];


        $timeline =
            getUserTimeline(
                $conn,
                (int)$target['user_id'],
                $workDate
            );


        $next =
            findNextTask(
                $timeline,
                $targetTable,
                $logId,
                $target['date'],
                normalizeTime(
                    $target['start_time']
                )
            );


        if ($next) {

            $targetStart =
                normalizeTime(
                    $target['start_time']
                );


            $newEndDt =
                makeEndDateTime(
                    $target['date'],
                    $targetStart,
                    $newEnd
                );


            $nextStartDt =
                makeStartDateTime(
                    $next['date'],
                    normalizeTime(
                        $next['start_time']
                    )
                );


            if (
                $newEndDt &&
                $nextStartDt &&
                $newEndDt >
                $nextStartDt
            ) {

                $preview['warnings'][] =
                    "The requested end time extends beyond the next task's start time. The next task will NOT be modified automatically.";
            }
        }


        /*
    |--------------------------------------------------------------------------
    | DATE AMENDMENT
    |--------------------------------------------------------------------------
    */
    } elseif ($field === 'date') {

        $parts =
            explode(
                '|',
                $newValue . '||'
            );


        $newDate =
            trim(
                (string)($parts[0] ?? '')
            );

        $newStart =
            normalizeTime(
                $parts[1] ?? null
            );

        $newEnd =
            normalizeTime(
                $parts[2] ?? null
            );


        $preview['requested_change'] = [

            'table' =>
            $targetTable,

            'id' =>
            $logId,

            'field' =>
            'date',

            'old_value' =>
            $target['date'],

            'new_value' =>
            $newDate,

            'old_start' =>
            $target['start_time'],

            'new_start' =>
            $newStart,

            'old_end' =>
            $target['end_time'],

            'new_end' =>
            $newEnd,

            'description' =>
            getDescription(
                $conn,
                (int)$target['task_description_id']
            )
        ];
    } else {

        throw new Exception(
            "Unsupported amendment field."
        );
    }


    return $preview;
}


/*
|--------------------------------------------------------------------------
| SECURITY
|--------------------------------------------------------------------------
*/

if (
    !$userId ||
    !in_array(
        $userRole,
        [
            'admin',
            'executive',
            'hr',
            'supervisor',
            'manager-supervisor'
        ]
    )
) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized'
    ]);

    exit;
}


$requestId =
    $_POST['request_id'] ?? null;

$decision =
    $_POST['decision'] ?? null;

$confirmed =
    isset($_POST['confirmed']) &&
    (string)$_POST['confirmed'] === '1';


if (
    !$requestId ||
    !in_array(
        $decision,
        ['Approved', 'Rejected']
    )
) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid input'
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| FETCH AMENDMENT
|--------------------------------------------------------------------------
*/

$stmt =
    $conn->prepare("
        SELECT *
        FROM dtr_amendments
        WHERE id = ?
        LIMIT 1
    ");

$stmt->bind_param(
    "i",
    $requestId
);

$stmt->execute();

$amendment =
    $stmt
    ->get_result()
    ->fetch_assoc();

$stmt->close();


if (!$amendment) {

    echo json_encode([
        'status' => 'error',
        'message' => 'Request not found'
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| ONLY PENDING REQUESTS
|--------------------------------------------------------------------------
*/

if (
    $amendment['status'] !== 'Pending'
) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'This amendment has already been processed.'
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| SUPERVISOR SELF APPROVAL
|--------------------------------------------------------------------------
*/

if (
    in_array($userRole, ['supervisor', 'manager-supervisor'], true) &&
    (int)$amendment['user_id'] ===
    (int)$userId
) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'You cannot approve or reject your own request.'
    ]);

    exit;
}

if (in_array($userRole, ['supervisor', 'manager-supervisor'], true)) {
    $isRecipient = (int)$amendment['recipient_id'] === (int)$userId;
    $inDept = false;

    $deptCheck = $conn->prepare("
        SELECT 1
        FROM user_departments ud_req
        JOIN user_departments ud_sup
          ON ud_req.department_id = ud_sup.department_id
        WHERE ud_req.user_id = ?
          AND ud_sup.user_id = ?
        LIMIT 1
    ");
    $requesterId = (int)$amendment['user_id'];
    $deptCheck->bind_param("ii", $requesterId, $userId);
    $deptCheck->execute();
    $inDept = $deptCheck->get_result()->num_rows > 0;
    $deptCheck->close();

    if (!$isRecipient && !$inDept) {
        echo json_encode([
            'status' => 'error',
            'message' => 'Unauthorized'
        ]);
        exit;
    }
}


/*
|--------------------------------------------------------------------------
| REJECT
|--------------------------------------------------------------------------
*/

if ($decision === 'Rejected') {

    $stmt =
        $conn->prepare("
            UPDATE dtr_amendments
            SET
                status = 'Rejected',
                processed_by = ?,
                processed_at = NOW()
            WHERE id = ?
              AND status = 'Pending'
        ");

    $stmt->bind_param(
        "ii",
        $userId,
        $requestId
    );

    if (!$stmt->execute()) {

        $error =
            $stmt->error;

        $stmt->close();

        echo json_encode([
            'status' => 'error',
            'message' => $error
        ]);

        exit;
    }

    $stmt->close();


    echo json_encode([
        'status' => 'success',
        'message' =>
        'Request rejected.'
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| APPROVAL INFORMATION
|--------------------------------------------------------------------------
*/

$logId =
    (int)(
        $amendment['log_id'] ?? 0
    );

$field =
    $amendment['field'] ?? '';

$newValue =
    trim(
        (string)(
            $amendment['new_value'] ?? ''
        )
    );


$targetTable =
    findLogTable(
        $conn,
        $logId
    );


if (!$targetTable) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Original log not found in either table.'
    ]);

    exit;
}


$target =
    getLog(
        $conn,
        $targetTable,
        $logId
    );


if (!$target) {

    echo json_encode([
        'status' => 'error',
        'message' =>
        'Unable to retrieve original task log.'
    ]);

    exit;
}


/*
|--------------------------------------------------------------------------
| CONFIRMATION / DRY RUN
|--------------------------------------------------------------------------
|
| IMPORTANT:
|
| This does NOT change the database.
|
*/

if (!$confirmed) {

    try {

        $preview =
            buildAmendmentPreview(
                $conn,
                $amendment,
                $targetTable,
                $target
            );


        echo json_encode([

            'status' =>
            'confirmation_required',

            'message' =>
            'Please review the requested amendment before approving.',

            'request_id' =>
            (int)$requestId,

            'log_id' =>
            $logId,

            'requested_change' =>
            $preview['requested_change'],

            'related_change' =>
            $preview['related_change'],

            'warnings' =>
            $preview['warnings']

        ]);
    } catch (Throwable $e) {

        error_log(
            '[DTR AMENDMENT PREVIEW] ' .
                $e->getMessage()
        );

        echo json_encode([
            'status' => 'error',
            'message' =>
            $e->getMessage()
        ]);
    }

    exit;
}


/*
|--------------------------------------------------------------------------
| ACTUAL APPROVAL
|--------------------------------------------------------------------------
*/

$conn->begin_transaction();

try {

    /*
    |--------------------------------------------------------------------------
    | Re-lock amendment
    |--------------------------------------------------------------------------
    |
    | Prevents two approvers from approving the same request.
    |
    */

    $stmt =
        $conn->prepare("
            SELECT *
            FROM dtr_amendments
            WHERE id = ?
            LIMIT 1
            FOR UPDATE
        ");

    $stmt->bind_param(
        "i",
        $requestId
    );

    $stmt->execute();

    $amendment =
        $stmt
        ->get_result()
        ->fetch_assoc();

    $stmt->close();


    if (
        !$amendment ||
        $amendment['status'] !== 'Pending'
    ) {

        throw new Exception(
            'This amendment has already been processed.'
        );
    }


    $logId =
        (int)$amendment['log_id'];

    $field =
        $amendment['field'];

    $newValue =
        trim(
            (string)$amendment['new_value']
        );


    /*
    |--------------------------------------------------------------------------
    | Resolve target table again
    |--------------------------------------------------------------------------
    */

    $targetTable =
        findLogTable(
            $conn,
            $logId
        );


    if (!$targetTable) {

        throw new Exception(
            'Original log not found.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | Get CURRENT target row
    |--------------------------------------------------------------------------
    |
    | Important:
    | We re-read it after the confirmation request.
    |
    */

    $target =
        getLog(
            $conn,
            $targetTable,
            $logId
        );


    if (!$target) {

        throw new Exception(
            'Unable to retrieve current task log.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | START TIME AMENDMENT
    |--------------------------------------------------------------------------
    */

    if ($field === 'start_time') {

        $parts =
            preg_split(
                '/\s+/',
                $newValue
            );


        $newDate = null;


        if (count($parts) >= 2) {

            $newDate =
                trim($parts[0]);

            $newStart =
                normalizeTime(
                    $parts[1]
                );
        } else {

            $newStart =
                normalizeTime(
                    $parts[0] ?? ''
                );
        }


        if (!$newStart) {

            throw new Exception(
                'Invalid start_time value.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Determine date to use
        |--------------------------------------------------------------------------
        */

        $effectiveDate =
            $newDate
            ?: $target['date'];


        /*
        |--------------------------------------------------------------------------
        | Find immediate previous task BEFORE modifying target
        |--------------------------------------------------------------------------
        */

        $targetWorkDate =
            !empty($target['work_date'])
            ? $target['work_date']
            : $target['date'];


        $timeline =
            getUserTimeline(
                $conn,
                (int)$target['user_id'],
                $targetWorkDate
            );


        $previous =
            findPreviousTask(
                $timeline,
                $targetTable,
                $logId,
                $effectiveDate,
                $newStart
            );


        /*
        |--------------------------------------------------------------------------
        | Update ONLY requested task
        |--------------------------------------------------------------------------
        */

        $sqlParts = [];
        $params   = [];
        $types    = "";


        if ($newDate) {

            $sqlParts[] =
                'date = ?';

            $params[] =
                $newDate;

            $types .= 's';
        }


        $sqlParts[] =
            'start_time = ?';

        $params[] =
            $newStart;

        $types .= 's';


        $sql =
            "UPDATE {$targetTable}
             SET " .
            implode(
                ', ',
                $sqlParts
            ) .
            " WHERE id = ?
              LIMIT 1";


        $params[] =
            $logId;

        $types .= 'i';


        $upd =
            $conn->prepare($sql);

        $upd->bind_param(
            $types,
            ...$params
        );


        if (!$upd->execute()) {

            throw new Exception(
                'Unable to update amended task: ' .
                    $upd->error
            );
        }

        $upd->close();


        /*
        |--------------------------------------------------------------------------
        | END SHIFT
        |--------------------------------------------------------------------------
        |
        | End Shift always has:
        |
        | start_time = end_time
        |
        */

        $currentDescription =
            getDescription(
                $conn,
                (int)$target['task_description_id']
            );


        $isTargetEndShift =
            strpos(
                strtolower(
                    $currentDescription
                ),
                'end shift'
            ) !== false;


        if ($isTargetEndShift) {

            $upd =
                $conn->prepare("
                    UPDATE {$targetTable}
                    SET end_time = ?
                    WHERE id = ?
                    LIMIT 1
                ");

            $upd->bind_param(
                "si",
                $newStart,
                $logId
            );


            if (!$upd->execute()) {

                throw new Exception(
                    'Unable to synchronize End Shift: ' .
                        $upd->error
                );
            }

            $upd->close();
        }


        /*
        |--------------------------------------------------------------------------
        | DIRECT PREVIOUS-TASK ALIGNMENT
        |--------------------------------------------------------------------------
        |
        | THIS IS THE ONLY OTHER TASK WE ARE ALLOWED TO TOUCH.
        |
        | We do NOT scan/fix the rest of the shift.
        |
        */

        if (
            $previous &&
            !isEndShift(
                $conn,
                !empty($previous['task_description_id'])
                    ? (int)$previous['task_description_id']
                    : null
            )
        ) {

            $previousTable =
                $previous['source_table'];

            $previousId =
                (int)$previous['id'];


            /*
            |--------------------------------------------------------------------------
            | Set previous end to the approved start.
            |--------------------------------------------------------------------------
            */

            /*$adj =
                $conn->prepare("
                    UPDATE {$previousTable}
                    SET end_time = ?
                    WHERE id = ?
                    LIMIT 1
                ");

            $adj->bind_param(
                "si",
                $newStart,
                $previousId
            );


            if (!$adj->execute()) {

                throw new Exception(
                    'Unable to align previous task: ' .
                        $adj->error
                );
            }

            $adj->close();*/


            $adj = $conn->prepare("
    UPDATE {$previousTable}
    SET
        end_time = ?,
        end_date = ?
    WHERE id = ?
    LIMIT 1
");

            $adj->bind_param(
                "ssi",
                $newStart,
                $effectiveDate,
                $previousId
            );

            if (!$adj->execute()) {
                throw new Exception(
                    'Unable to align previous task: ' . $adj->error
                );
            }

            $adj->close();



            /*
            |--------------------------------------------------------------------------
            | Recalculate ONLY previous task.
            |--------------------------------------------------------------------------
            */

            /*recompute_work_date_and_end_date(
                $conn,
                $previousTable,
                $previousId
            );*/

            recompute_duration_overnight(
                $conn,
                $previousTable,
                $previousId
            );
        }


        /*
        |--------------------------------------------------------------------------
        | Recalculate ONLY amended task.
        |--------------------------------------------------------------------------
        */

        recompute_work_date_and_end_date(
            $conn,
            $targetTable,
            $logId
        );

        recompute_duration_overnight(
            $conn,
            $targetTable,
            $logId
        );


        /*
    |--------------------------------------------------------------------------
    | END TIME AMENDMENT
    |--------------------------------------------------------------------------
    |
    | Only the requested task is modified.
    |
    | The next task is NEVER automatically modified.
    |--------------------------------------------------------------------------
    */
    } elseif ($field === 'end_time') {

        $newEnd =
            normalizeTime(
                $newValue
            );


        if (!$newEnd) {

            throw new Exception(
                'Invalid end_time value.'
            );
        }


        $upd =
            $conn->prepare("
                UPDATE {$targetTable}
                SET end_time = ?
                WHERE id = ?
                LIMIT 1
            ");

        $upd->bind_param(
            "si",
            $newEnd,
            $logId
        );


        if (!$upd->execute()) {

            throw new Exception(
                'Unable to update end time: ' .
                    $upd->error
            );
        }

        $upd->close();


        /*
        |--------------------------------------------------------------------------
        | Recalculate ONLY requested task.
        |--------------------------------------------------------------------------
        */

        recompute_work_date_and_end_date(
            $conn,
            $targetTable,
            $logId
        );

        recompute_duration_overnight(
            $conn,
            $targetTable,
            $logId
        );


        /*
    |--------------------------------------------------------------------------
    | DATE AMENDMENT
    |--------------------------------------------------------------------------
    |
    | Only fields contained in the amendment are changed.
    |--------------------------------------------------------------------------
    */
    } elseif ($field === 'date') {

        $parts =
            explode(
                '|',
                $newValue . '||'
            );


        $newDate =
            trim(
                (string)(
                    $parts[0] ?? ''
                )
            );

        $newStart =
            normalizeTime(
                $parts[1] ?? null
            );

        $newEnd =
            normalizeTime(
                $parts[2] ?? null
            );


        $sqlParts = [];
        $params   = [];
        $types    = "";


        if ($newDate !== '') {

            $sqlParts[] =
                'date = ?';

            $params[] =
                $newDate;

            $types .= 's';
        }


        if ($newStart !== null) {

            $sqlParts[] =
                'start_time = ?';

            $params[] =
                $newStart;

            $types .= 's';
        }


        if ($newEnd !== null) {

            $sqlParts[] =
                'end_time = ?';

            $params[] =
                $newEnd;

            $types .= 's';
        }


        if (!empty($sqlParts)) {

            $sql =
                "UPDATE {$targetTable}
                 SET " .
                implode(
                    ', ',
                    $sqlParts
                ) .
                " WHERE id = ?
                  LIMIT 1";


            $params[] =
                $logId;

            $types .= 'i';


            $upd =
                $conn->prepare($sql);

            $upd->bind_param(
                $types,
                ...$params
            );


            if (!$upd->execute()) {

                throw new Exception(
                    'Unable to update date amendment: ' .
                        $upd->error
                );
            }

            $upd->close();
        }


        /*
        |--------------------------------------------------------------------------
        | Only amended task is recalculated.
        |--------------------------------------------------------------------------
        */

        recompute_work_date_and_end_date(
            $conn,
            $targetTable,
            $logId
        );

        recompute_duration_overnight(
            $conn,
            $targetTable,
            $logId
        );
    } else {

        throw new Exception(
            'Unsupported amendment field.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | APPROVE AMENDMENT
    |--------------------------------------------------------------------------
    */

    $statusStmt =
        $conn->prepare("
            UPDATE dtr_amendments
            SET
                status = 'Approved',
                processed_by = ?,
                processed_at = NOW()
            WHERE id = ?
              AND status = 'Pending'
        ");

    $statusStmt->bind_param(
        "ii",
        $userId,
        $requestId
    );


    if (!$statusStmt->execute()) {

        throw new Exception(
            'Unable to approve amendment: ' .
                $statusStmt->error
        );
    }


    if (
        $statusStmt->affected_rows !== 1
    ) {

        throw new Exception(
            'Amendment could not be approved.'
        );
    }


    $statusStmt->close();


    /*
    |--------------------------------------------------------------------------
    | COMMIT
    |--------------------------------------------------------------------------
    */

    $conn->commit();


    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    echo json_encode([

        'status' =>
        'success',

        'message' =>
        'Amendment approved successfully.',

        /*
        | 1 means the requested task itself was changed.
        | related_count indicates whether its immediate previous
        | task boundary was also adjusted.
        */

        'related_count' => (
            isset($previous) &&
            $previous
        )
            ? 1
            : 0

    ]);
} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | ROLLBACK
    |--------------------------------------------------------------------------
    */

    $conn->rollback();


    error_log(
        '[DTR AMENDMENT ERROR] ' .
            $e->getMessage()
    );


    echo json_encode([

        'status' =>
        'error',

        'message' =>
        'Approval failed. No changes were saved.',

        'debug' =>
        $e->getMessage()

    ]);
}
