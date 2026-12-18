<?php
/**
 * api/proposal-live-sync.php
 *
 * Google-Docs-style real-time collaborative sync endpoint with field-level & row-level merging
 * for Create & Edit Proposal.
 * Supports:
 *  - action=push : atomically merges only changed scalar fields & Target Participants row operations
 *                  (upserts + explicit deletes by row_uid) without overwriting other collaborators' work.
 *  - action=pull : updates presence heartbeat and returns merged server revision, per-field revisions,
 *                  merged participant rows + deleted tombstones, and active editors.
 */
header('Content-Type: application/json; charset=UTF-8');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('faculty', 'program_head', 'admin1', 'admin2');

$user  = currentUser();
$db    = getDB();
$uid   = (int)($user['id'] ?? 0);
$uName = trim((string)($user['name'] ?? 'Collaborator'));

// Self-healing table & column setup
try {
    $db->exec("
        CREATE TABLE IF NOT EXISTS proposal_live_sync (
            sync_key VARCHAR(80) PRIMARY KEY,
            activity_id INT NOT NULL DEFAULT 0,
            revision BIGINT NOT NULL DEFAULT 1,
            fields_json LONGTEXT NULL,
            tables_json LONGTEXT NULL,
            active_editors_json TEXT NULL,
            last_updated_by INT NULL DEFAULT NULL,
            last_updated_name VARCHAR(150) NULL DEFAULT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Live sync storage unavailable.']);
    exit;
}

ensureDynamicTableRowUidColumns($db);

$rawBody  = file_get_contents('php://input');
$jsonBody = ($rawBody !== '' && $rawBody !== false) ? json_decode($rawBody, true) : null;
$params   = is_array($jsonBody) ? $jsonBody : array_merge($_GET, $_POST);

$action     = strtolower(trim((string)($params['action'] ?? $_GET['action'] ?? 'pull')));
$activityId = (int)($params['activity_id'] ?? 0);
$sessionTok = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($params['session_token'] ?? ''));

$syncKey = $activityId > 0
    ? ('act_' . $activityId)
    : ($sessionTok !== '' ? ('draft_' . substr($sessionTok, 0, 64)) : '');

if ($syncKey === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing activity_id or session_token.']);
    exit;
}

if ($activityId > 0) {
    $neededPerm = ($action === 'push') ? 'modify' : 'view';
    if (!canUserAccessActivity($activityId, $neededPerm, $uid, $user['role'], $user['dept'] ?? '')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Access denied for live sync.']);
        exit;
    }
}

$ALLOWED_ACTIVITY_COLS = [
    'title'                  => 'title',
    'source'                 => 'source',
    'venue'                  => 'venue',
    'venue_address'          => 'venue_address',
    'theme'                  => 'theme',
    'semester'               => 'semester',
    'event_date'             => 'event_date',
    'end_date'               => 'end_date',
    'start_time'             => 'start_time',
    'end_time'               => 'end_time',
    'description'            => 'description',
    'rationale'              => 'rationale',
    'general_objectives'     => 'general_objectives',
    'specific_objectives'    => 'specific_objectives',
    'involved_subjects'      => 'involved_subjects',
    'target_participants'    => 'target_participants',
    'kpi_targets'            => 'kpi_targets',
    'evaluation_method'      => 'evaluation_method',
    'evaluation_stakeholder' => 'evaluation_stakeholder',
    'google_form_link'       => 'google_form_link',
    'evaluation_questions'   => 'evaluation_questions',
];

$FLOOR_PLAN_TEXT_FIELDS = [
    'floor_plan_notes' => true,
    'floor_plan_json'  => true,
    'floor_plan_image' => true,
];

$GUIDELINES_TEXT_FIELDS = [
    'guidelines_mechanics'      => 'mechanics',
    'guidelines_criteria'       => 'criteria',
    'guidelines_scoring'        => 'scoring_system',
    'guidelines_regular_awards' => 'regular_awards',
    'guidelines_awards'         => 'special_awards',
];

$MERGEABLE_TEXT_FIELDS = [
    'title'                     => true,
    'theme'                     => true,
    'venue'                     => true,
    'venue_address'             => true,
    'description'               => true,
    'rationale'                 => true,
    'general_objectives'        => true,
    'specific_objectives'       => true,
    'involved_subjects'         => true,
    'kpi_targets'               => true,
    'evaluation_method'         => true,
    'floor_plan_notes'          => true,
    'guidelines_mechanics'      => true,
    'guidelines_criteria'       => true,
    'guidelines_scoring'        => true,
    'guidelines_regular_awards' => true,
    'guidelines_awards'         => true,
];

$TABLE_SYNC_META = [
    'participants' => [
        'db_table' => 'activity_participants',
        'prefix'   => 'ap_',
        'del_key'  => 'deleted_participant_uids',
        'cols'     => ['subject_section', 'participants_count', 'teacher_name'],
    ],
    'materials' => [
        'db_table' => 'materials',
        'prefix'   => 'mat_',
        'del_key'  => 'deleted_materials_uids',
        'cols'     => ['item_name', 'description', 'quantity', 'provider', 'billing_unit', 'rate', 'est_cost'],
    ],
    'program' => [
        'db_table' => 'program_sequence',
        'prefix'   => 'prog_',
        'del_key'  => 'deleted_program_uids',
        'cols'     => ['time_slot', 'segment', 'description', 'person_ic', 'sort_order'],
    ],
    'schedules' => [
        'db_table' => 'schedules',
        'prefix'   => 'sched_',
        'del_key'  => 'deleted_schedules_uids',
        'cols'     => ['sched_date', 'event_name', 'schedule_type', 'venue', 'organizer'],
    ],
    'manpower' => [
        'db_table' => 'manpower',
        'prefix'   => 'mp_',
        'del_key'  => 'deleted_manpower_uids',
        'cols'     => ['role', 'assigned_person', 'type', 'member_count'],
    ],
    'kpi' => [
        'db_table' => 'kpi_evaluations',
        'prefix'   => 'kpi_',
        'del_key'  => 'deleted_kpi_uids',
        'cols'     => ['indicator', 'target_metric', 'evaluation_method'],
    ],
];

function pruneAndUpdateEditors(?string $rawJson, int $uid, string $uName, string $uRole, string $activeField = ''): array
{
    $editors = $rawJson ? (json_decode($rawJson, true) ?: []) : [];
    $now = time();
    $clean = [];
    foreach ($editors as $k => $info) {
        if (!is_array($info)) continue;
        $lastSeen = (int)($info['last_seen'] ?? 0);
        if (($now - $lastSeen) <= 20) {
            $clean[(string)$k] = $info;
        }
    }
    $clean[(string)$uid] = [
        'user_id'      => $uid,
        'name'         => $uName,
        'role'         => $uRole,
        'active_field' => $activeField,
        'last_seen'    => $now,
    ];
    return $clean;
}

function normalizeSyncTableRow(string $tblKey, array $raw, int $rev = 1, int $updatedBy = 0): array
{
    $uid = normalizeCollabRowUid((string)($raw['uid'] ?? ''), $tblKey . '_', 0);
    if ($tblKey === 'participants') {
        return [
            'uid'        => $uid,
            'section'    => trim((string)($raw['section'] ?? ($raw['subject_section'] ?? ''))),
            'count'      => (string)max(0, (int)($raw['count'] ?? ($raw['participants_count'] ?? 0))),
            'teacher'    => trim((string)($raw['teacher'] ?? ($raw['teacher_name'] ?? ''))),
            'rev'        => $rev,
            'updated_by' => $updatedBy,
        ];
    }
    if ($tblKey === 'materials') {
        $prov = strtolower(trim((string)($raw['provider'] ?? 'in_house')));
        $prov = ($prov === 'rental') ? 'rental' : 'in_house';
        $unit = trim((string)($raw['billing_unit'] ?? 'fixed'));
        if (!in_array($unit, ['per_hour', 'per_day', 'fixed'], true)) $unit = 'fixed';
        return [
            'uid'          => $uid,
            'item_name'    => trim((string)($raw['item_name'] ?? '')),
            'description'  => trim((string)($raw['description'] ?? '')),
            'quantity'     => (string)max(0, (int)($raw['quantity'] ?? 1)),
            'provider'     => $prov,
            'billing_unit' => $unit,
            'rate'         => number_format((float)($raw['rate'] ?? 0), 2, '.', ''),
            'est_cost'     => number_format((float)($raw['est_cost'] ?? 0), 2, '.', ''),
            'rev'          => $rev,
            'updated_by'   => $updatedBy,
        ];
    }
    if ($tblKey === 'program') {
        $tRaw = trim((string)($raw['time_slot'] ?? ''));
        $tClean = $tRaw !== '' ? (function_exists('to24HourTime') ? (to24HourTime($tRaw) ?? $tRaw) : $tRaw) : '';
        if (strlen($tClean) > 5 && preg_match('/^\d{2}:\d{2}:\d{2}$/', $tClean)) {
            $tClean = substr($tClean, 0, 5);
        }
        return [
            'uid'         => $uid,
            'time_slot'   => $tClean,
            'segment'     => trim((string)($raw['segment'] ?? '')),
            'description' => trim((string)($raw['description'] ?? '')),
            'person_ic'   => trim((string)($raw['person_ic'] ?? '')),
            'sort_order'  => (int)($raw['sort_order'] ?? 0),
            'rev'         => $rev,
            'updated_by'  => $updatedBy,
        ];
    }
    if ($tblKey === 'schedules') {
        $sType = trim((string)($raw['schedule_type'] ?? 'main_event'));
        if (!in_array($sType, ['preparation', 'main_event', 'sub_event'], true)) $sType = 'main_event';
        return [
            'uid'           => $uid,
            'sched_date'    => trim((string)($raw['sched_date'] ?? '')),
            'event_name'    => trim((string)($raw['event_name'] ?? '')),
            'schedule_type' => $sType,
            'venue'         => trim((string)($raw['venue'] ?? '')),
            'organizer'     => trim((string)($raw['organizer'] ?? '')),
            'rev'           => $rev,
            'updated_by'    => $updatedBy,
        ];
    }
    if ($tblKey === 'kpi') {
        $ind = trim((string)($raw['indicator'] ?? ($raw['criteria'] ?? '')));
        $tgt = trim((string)($raw['target_metric'] ?? ''));
        if ($tgt === '' && !empty($raw['rating'])) {
            $tgt = 'Rating: ' . trim((string)$raw['rating']);
        }
        $mtd = trim((string)($raw['evaluation_method'] ?? ''));
        if ($mtd === '' && (!empty($raw['criteria']) || !empty($raw['rating']))) {
            $mtd = 'Student Evaluation';
        }
        return [
            'uid'               => $uid,
            'indicator'         => $ind,
            'target_metric'     => $tgt,
            'evaluation_method' => $mtd,
            'rev'               => $rev,
            'updated_by'        => $updatedBy,
        ];
    }
    // manpower
    $mType = strtolower(trim((string)($raw['type'] ?? 'faculty')));
    if (!in_array($mType, ['faculty', 'staff', 'student'], true)) $mType = 'faculty';
    return [
        'uid'             => $uid,
        'role'            => trim((string)($raw['role'] ?? '')),
        'assigned_person' => trim((string)($raw['assigned_person'] ?? '')),
        'type'            => $mType,
        'member_count'    => (string)max(0, (int)($raw['member_count'] ?? 1)),
        'rev'             => $rev,
        'updated_by'      => $updatedBy,
    ];
}

function isSyncTableRowBlank(string $tblKey, array $row): bool
{
    if ($tblKey === 'participants') {
        return $row['section'] === '' && (int)$row['count'] === 0 && $row['teacher'] === '';
    }
    if ($tblKey === 'materials') {
        return $row['item_name'] === '' && $row['description'] === '';
    }
    if ($tblKey === 'program') {
        return $row['segment'] === '' && $row['description'] === '' && $row['time_slot'] === '' && $row['person_ic'] === '';
    }
    if ($tblKey === 'schedules') {
        return $row['event_name'] === '' && $row['sched_date'] === '' && $row['venue'] === '';
    }
    if ($tblKey === 'kpi') {
        return $row['indicator'] === '' && $row['target_metric'] === '' && $row['evaluation_method'] === '';
    }
    return $row['assigned_person'] === '' && $row['role'] === '';
}

function seedStateFromDatabase(PDO $db, int $activityId, array $allowedCols, array $guidelinesCols = []): array
{
    $fields = [];
    $emptyState = [
        'fields'       => $fields,
        'participants' => [],
        'materials'    => [],
        'program'      => [],
        'schedules'    => [],
        'manpower'     => [],
        'kpi'          => [],
    ];
    if ($activityId <= 0) {
        return $emptyState;
    }

    try {
        $actStmt = $db->prepare("SELECT * FROM activities WHERE id = ? LIMIT 1");
        $actStmt->execute([$activityId]);
        $actRow = $actStmt->fetch(PDO::FETCH_ASSOC);
        if ($actRow) {
            foreach ($allowedCols as $fieldKey => $dbCol) {
                if (array_key_exists($dbCol, $actRow) && $actRow[$dbCol] !== null) {
                    $fields[$fieldKey] = (string)$actRow[$dbCol];
                }
            }
        }
    } catch (\Throwable $e) {}

    try {
        $fpStmt = $db->prepare("SELECT notes, canvas_json FROM floor_plans WHERE activity_id = ? LIMIT 1");
        $fpStmt->execute([$activityId]);
        $fpRow = $fpStmt->fetch(PDO::FETCH_ASSOC);
        if ($fpRow) {
            if ($fpRow['notes'] !== null) {
                $fields['floor_plan_notes'] = (string)$fpRow['notes'];
            }
            if (!empty($fpRow['canvas_json'])) {
                $fields['floor_plan_json'] = (string)$fpRow['canvas_json'];
            }
        }
    } catch (\Throwable $e) {}

    if (!empty($guidelinesCols)) {
        try {
            $glStmt = $db->prepare("SELECT * FROM guidelines WHERE activity_id = ? LIMIT 1");
            $glStmt->execute([$activityId]);
            $glRow = $glStmt->fetch(PDO::FETCH_ASSOC);
            if ($glRow) {
                foreach ($guidelinesCols as $fieldKey => $dbCol) {
                    if (array_key_exists($dbCol, $glRow) && $glRow[$dbCol] !== null) {
                        $fields[$fieldKey] = (string)$glRow[$dbCol];
                    }
                }
            }
        } catch (\Throwable $e) {}
    }

    $loadRows = static function (string $sql, string $tblKey, string $prefix) use ($db, $activityId): array {
        $out = [];
        try {
            $st = $db->prepare($sql);
            $st->execute([$activityId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $r['uid'] = trim((string)($r['row_uid'] ?? '')) ?: ($prefix . (int)$r['id']);
                $out[] = normalizeSyncTableRow($tblKey, $r, 1, 0);
            }
        } catch (\Throwable $e) {}
        return $out;
    };

    $emptyState['fields']       = $fields;
    $emptyState['participants'] = $loadRows("SELECT * FROM activity_participants WHERE activity_id = ? ORDER BY row_no ASC, id ASC", 'participants', 'ap_');
    $emptyState['materials']    = $loadRows("SELECT * FROM materials WHERE activity_id = ? ORDER BY id ASC", 'materials', 'mat_');
    $emptyState['program']      = $loadRows("SELECT * FROM program_sequence WHERE activity_id = ? ORDER BY sort_order ASC, id ASC", 'program', 'prog_');
    $emptyState['schedules']    = $loadRows("SELECT * FROM schedules WHERE activity_id = ? ORDER BY id ASC", 'schedules', 'sched_');
    $emptyState['manpower']     = $loadRows("SELECT * FROM manpower WHERE activity_id = ? ORDER BY id ASC", 'manpower', 'mp_');
    $emptyState['kpi']          = $loadRows("SELECT * FROM kpi_evaluations WHERE activity_id = ? ORDER BY id ASC", 'kpi', 'kpi_');

    return $emptyState;
}

function normalizeParticipantUid(?string $rawUid, int $fallbackIdx = 0): string
{
    $clean = preg_replace('/[^a-zA-Z0-9_:-]/', '', trim((string)$rawUid));
    if ($clean === '') {
        return 'row_' . $fallbackIdx . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
    }
    return substr($clean, 0, 64);
}

if ($action === 'push') {
    $incomingFields = is_array($params['fields'] ?? null) ? $params['fields'] : [];
    $baseFields     = is_array($params['base_fields'] ?? null) ? $params['base_fields'] : [];
    $incomingOps    = is_array($params['participant_ops'] ?? null) ? $params['participant_ops'] : null;
    $tableOpsMap    = is_array($params['table_ops'] ?? null) ? $params['table_ops'] : [];
    if ($incomingOps !== null && !isset($tableOpsMap['participants'])) {
        $tableOpsMap['participants'] = $incomingOps;
    }
    $legacyTables   = is_array($params['tables'] ?? null) ? $params['tables'] : [];
    $activeField    = trim((string)($params['active_field'] ?? ''));

    try {
        $db->beginTransaction();

        // Ensure sync row exists before locking it
        $db->prepare("INSERT IGNORE INTO proposal_live_sync (sync_key, activity_id, revision) VALUES (?, ?, 1)")
           ->execute([$syncKey, $activityId]);

        $lockStmt = $db->prepare("SELECT * FROM proposal_live_sync WHERE sync_key = ? FOR UPDATE");
        $lockStmt->execute([$syncKey]);
        $existing = $lockStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $prevRev      = max(1, (int)($existing['revision'] ?? 1));
        $newRev       = $prevRev + 1;
        $storedFields = json_decode((string)($existing['fields_json'] ?? ''), true);
        $storedTables = json_decode((string)($existing['tables_json'] ?? ''), true);

        if (!is_array($storedFields) || (empty($storedFields) && $activityId > 0)) {
            $seeded = seedStateFromDatabase($db, $activityId, $ALLOWED_ACTIVITY_COLS, $GUIDELINES_TEXT_FIELDS);
            if (!is_array($storedFields) || empty($storedFields)) {
                $storedFields = $seeded['fields'];
            }
            if (!is_array($storedTables)) {
                $storedTables = [];
            }
            foreach (array_keys($TABLE_SYNC_META) as $tk) {
                if (empty($storedTables[$tk])) {
                    $storedTables[$tk] = $seeded[$tk] ?? [];
                }
            }
        }
        $storedFields = is_array($storedFields) ? $storedFields : [];
        $storedTables = is_array($storedTables) ? $storedTables : [];

        // If DB seeded rows for tables or guidelines/floorplan not yet initialized, backfill once
        if ($activityId > 0) {
            $needsSeed = false;
            foreach (array_keys($TABLE_SYNC_META) as $tk) {
                if (!array_key_exists($tk, $storedTables)) {
                    $needsSeed = true;
                    break;
                }
            }
            if (!$needsSeed) {
                foreach (array_merge(array_keys($GUIDELINES_TEXT_FIELDS), ['floor_plan_json', 'evaluation_questions']) as $fk) {
                    if (!array_key_exists($fk, $storedFields)) {
                        $needsSeed = true;
                        break;
                    }
                }
            }
            if ($needsSeed) {
                $seeded = seedStateFromDatabase($db, $activityId, $ALLOWED_ACTIVITY_COLS, $GUIDELINES_TEXT_FIELDS);
                foreach (array_keys($TABLE_SYNC_META) as $tk) {
                    if (!array_key_exists($tk, $storedTables)) {
                        $storedTables[$tk] = $seeded[$tk] ?? [];
                    }
                }
                foreach ($seeded['fields'] as $sFk => $sVal) {
                    if (!array_key_exists($sFk, $storedFields)) {
                        $storedFields[$sFk] = $sVal;
                    }
                }
            }
        }

        $fieldRevs = is_array($storedTables['_field_revs'] ?? null) ? $storedTables['_field_revs'] : [];
        $fieldMeta = is_array($storedTables['_field_by'] ?? null) ? $storedTables['_field_by'] : [];

        // 1. Field-level merge with baseline 3-way text merge so simultaneous edits combine instead of overwriting
        $changedDbCols = [];
        $changedFloorPlanNotes = null;
        $changedFloorPlanJson  = null;
        $changedFloorPlanImage = null;
        $changedGuidelinesCols = [];
        foreach ($incomingFields as $fKey => $fVal) {
            $fKeyStr = trim((string)$fKey);
            $isActivityCol   = isset($ALLOWED_ACTIVITY_COLS[$fKeyStr]);
            $isFpCol         = isset($FLOOR_PLAN_TEXT_FIELDS[$fKeyStr]);
            $isGuidelinesCol = isset($GUIDELINES_TEXT_FIELDS[$fKeyStr]);
            if (!$isActivityCol && !$isFpCol && !$isGuidelinesCol) continue;

            // Never store giant base64 image payload permanently inside fields_json; write it cleanly to file_path
            if ($fKeyStr === 'floor_plan_image') {
                $rawDataUrl = is_scalar($fVal) ? trim((string)$fVal) : '';
                if (str_starts_with($rawDataUrl, 'data:image/png;base64,') && strlen($rawDataUrl) > 300) {
                    $changedFloorPlanImage = $rawDataUrl;
                }
                continue;
            }

            $mineVal = is_scalar($fVal) ? trim((string)$fVal) : '';

            $serverVal = array_key_exists($fKeyStr, $storedFields) ? (string)$storedFields[$fKeyStr] : '';
            $mergedVal = $mineVal;
            if (isset($MERGEABLE_TEXT_FIELDS[$fKeyStr]) && array_key_exists($fKeyStr, $baseFields)) {
                $baseVal = is_scalar($baseFields[$fKeyStr]) ? trim((string)$baseFields[$fKeyStr]) : '';
                if ($serverVal !== $baseVal && $serverVal !== '' && $mineVal !== $baseVal && $mineVal !== $serverVal) {
                    $mergedVal = threeWayTextMerge($baseVal, $serverVal, $mineVal);
                } elseif ($serverVal !== $baseVal && $mineVal === $baseVal) {
                    $mergedVal = $serverVal;
                }
            }

            if (!array_key_exists($fKeyStr, $storedFields) || (string)$storedFields[$fKeyStr] !== $mergedVal) {
                $storedFields[$fKeyStr] = $mergedVal;
                $fieldRevs[$fKeyStr]    = $newRev;
                $fieldMeta[$fKeyStr]    = $uid;
            }
            if ($isActivityCol) {
                $changedDbCols[$ALLOWED_ACTIVITY_COLS[$fKeyStr]] = $mergedVal;
            } elseif ($fKeyStr === 'floor_plan_notes') {
                $changedFloorPlanNotes = $mergedVal;
            } elseif ($fKeyStr === 'floor_plan_json') {
                $changedFloorPlanJson = $mergedVal;
            } elseif ($isGuidelinesCol) {
                $changedGuidelinesCols[$GUIDELINES_TEXT_FIELDS[$fKeyStr]] = $mergedVal;
            }
        }

        // 2. Row-level incremental merge across ALL dynamic tables
        $mutatedTables = [];
        foreach ($TABLE_SYNC_META as $tblKey => $tMeta) {
            $delKey = $tMeta['del_key'];
            $deletedTombstones = is_array($storedTables[$delKey] ?? null) ? $storedTables[$delKey] : [];
            $existingRows = is_array($storedTables[$tblKey] ?? null) ? $storedTables[$tblKey] : [];

            $rowsByUid = [];
            $rowOrder  = [];
            foreach ($existingRows as $idx => $eRow) {
                if (!is_array($eRow)) continue;
                $normR = normalizeSyncTableRow($tblKey, $eRow, (int)($eRow['rev'] ?? 1), (int)($eRow['updated_by'] ?? 0));
                $u = $normR['uid'];
                $rowsByUid[$u] = $normR;
                $rowOrder[] = $u;
            }

            $tblOps = is_array($tableOpsMap[$tblKey] ?? null) ? $tableOpsMap[$tblKey] : null;
            $tblMutated = false;

            if ($tblOps !== null) {
                $upserts    = is_array($tblOps['upserts'] ?? null) ? $tblOps['upserts'] : [];
                $deletes    = is_array($tblOps['deletes'] ?? null) ? $tblOps['deletes'] : [];
                $replaceAll = !empty($tblOps['replace_all']);

                if ($replaceAll) {
                    foreach (array_keys($rowsByUid) as $oldUid) {
                        $deletedTombstones[$oldUid] = $newRev;
                    }
                    $rowsByUid = [];
                    $rowOrder  = [];
                    $tblMutated = true;
                }

                foreach ($deletes as $delRaw) {
                    $delUid = normalizeCollabRowUid((string)$delRaw, $tMeta['prefix'], 0);
                    if (isset($rowsByUid[$delUid])) {
                        unset($rowsByUid[$delUid]);
                        $rowOrder = array_values(array_filter($rowOrder, static fn($idVal) => $idVal !== $delUid));
                        $tblMutated = true;
                    }
                    $deletedTombstones[$delUid] = $newRev;
                }

                foreach ($upserts as $uIdx => $uRow) {
                    if (!is_array($uRow)) continue;
                    $normU = normalizeSyncTableRow($tblKey, $uRow, $newRev, $uid);
                    $u = $normU['uid'];
                    if (!isset($rowsByUid[$u]) && isSyncTableRowBlank($tblKey, $normU)) {
                        continue;
                    }
                    unset($deletedTombstones[$u]);
                    if (!isset($rowsByUid[$u])) {
                        $rowOrder[] = $u;
                    }
                    $rowsByUid[$u] = $normU;
                    $tblMutated = true;
                }
            } elseif ($tblKey === 'participants' && isset($legacyTables['participants']) && is_array($legacyTables['participants'])) {
                foreach ($legacyTables['participants'] as $lIdx => $lRow) {
                    if (!is_array($lRow)) continue;
                    $normL = normalizeSyncTableRow('participants', $lRow, $newRev, $uid);
                    if (isSyncTableRowBlank('participants', $normL)) continue;
                    $u = normalizeCollabRowUid($lRow['uid'] ?? ('sec_' . md5(strtolower($normL['section']))), 'ap_', $lIdx);
                    $normL['uid'] = $u;
                    if (!isset($rowsByUid[$u])) {
                        $rowOrder[] = $u;
                    }
                    $rowsByUid[$u] = $normL;
                    $tblMutated = true;
                }
            }

            foreach ($deletedTombstones as $tUid => $tRev) {
                if (($newRev - (int)$tRev) > 60) {
                    unset($deletedTombstones[$tUid]);
                }
            }

            $mergedList = [];
            foreach ($rowOrder as $u) {
                if (!isset($rowsByUid[$u])) continue;
                $mergedList[] = $rowsByUid[$u];
            }

            if ($tblKey === 'participants' && $tblMutated) {
                $totalMergedParticipants = 0;
                foreach ($mergedList as $mr) {
                    $totalMergedParticipants += max(0, (int)($mr['count'] ?? 0));
                }
                $storedFields['target_participants'] = (string)$totalMergedParticipants;
                $fieldRevs['target_participants']    = $newRev;
                $fieldMeta['target_participants']    = $uid;
                $changedDbCols['target_participants'] = (string)$totalMergedParticipants;
            }

            $storedTables[$tblKey] = $mergedList;
            $storedTables[$delKey] = $deletedTombstones;
            if ($tblMutated) {
                $mutatedTables[$tblKey] = $mergedList;
            }
        }

        $storedTables['_field_revs'] = $fieldRevs;
        $storedTables['_field_by']   = $fieldMeta;

        $editors     = pruneAndUpdateEditors($existing['active_editors_json'] ?? null, $uid, $uName, $user['role'] ?? 'faculty', $activeField);
        $fieldsJson  = json_encode($storedFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $tablesJson  = json_encode($storedTables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $editorsJson = json_encode($editors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $updSync = $db->prepare("
            UPDATE proposal_live_sync
            SET revision = ?,
                fields_json = ?,
                tables_json = ?,
                active_editors_json = ?,
                last_updated_by = ?,
                last_updated_name = ?
            WHERE sync_key = ?
        ");
        $updSync->execute([$newRev, $fieldsJson, $tablesJson, $editorsJson, $uid, $uName, $syncKey]);

        // Persist changed scalar columns & merged dynamic rows to core tables
        $serverUpdatedAt = '';
        if ($activityId > 0) {
            $setParts = ['updated_at = NOW()'];
            $setVals  = [];
            foreach ($changedDbCols as $dbCol => $valStr) {
                if (in_array($dbCol, ['event_date', 'end_date', 'start_time', 'end_time'], true) && $valStr === '') {
                    continue;
                }
                if (($dbCol === 'start_time' || $dbCol === 'end_time') && function_exists('parseTimeToMinutes')) {
                    $mins = parseTimeToMinutes($valStr);
                    if ($mins === null || $mins < 360 || $mins > 1200) {
                        continue;
                    }
                }
                $setParts[] = "{$dbCol} = ?";
                $setVals[]  = $valStr;
            }
            $setVals[] = $activityId;
            $db->prepare("UPDATE activities SET " . implode(', ', $setParts) . " WHERE id = ? AND status IN ('draft', 'submitted', 'returned_for_revision')")
               ->execute($setVals);

            if ($changedFloorPlanNotes !== null || $changedFloorPlanJson !== null || $changedFloorPlanImage !== null) {
                $savedFpFileRel = null;
                if ($changedFloorPlanImage !== null) {
                    $parts = explode(',', $changedFloorPlanImage, 2);
                    $binPng = isset($parts[1]) ? base64_decode($parts[1], true) : false;
                    if ($binPng !== false && strlen($binPng) > 150) {
                        $uploadDir = __DIR__ . '/../uploads/floorplans/';
                        if (!is_dir($uploadDir)) @mkdir($uploadDir, 0777, true);
                        $filename = 'fp_' . $activityId . '_live.png';
                        if (@file_put_contents($uploadDir . $filename, $binPng) !== false) {
                            $savedFpFileRel = 'uploads/floorplans/' . $filename;
                        }
                    }
                }
                $fpChk = $db->prepare("SELECT id, file_path, notes, canvas_json FROM floor_plans WHERE activity_id = ? LIMIT 1");
                $fpChk->execute([$activityId]);
                $existingFpRow = $fpChk->fetch(PDO::FETCH_ASSOC);
                if ($existingFpRow) {
                    $nextNotes = ($changedFloorPlanNotes !== null) ? $changedFloorPlanNotes : (string)($existingFpRow['notes'] ?? '');
                    $nextJson  = ($changedFloorPlanJson !== null) ? $changedFloorPlanJson : ($existingFpRow['canvas_json'] ?? null);
                    $nextPath  = ($savedFpFileRel !== null) ? $savedFpFileRel : ($existingFpRow['file_path'] ?? null);
                    $db->prepare("UPDATE floor_plans SET file_path = ?, notes = ?, canvas_json = ? WHERE activity_id = ?")
                       ->execute([$nextPath, $nextNotes, $nextJson, $activityId]);
                } else {
                    $db->prepare("INSERT INTO floor_plans (activity_id, file_path, notes, canvas_json) VALUES (?, ?, ?, ?)")
                       ->execute([$activityId, $savedFpFileRel, ($changedFloorPlanNotes ?? ''), $changedFloorPlanJson]);
                }
            }

            if (!empty($changedGuidelinesCols)) {
                $glChk = $db->prepare("SELECT id FROM guidelines WHERE activity_id = ? LIMIT 1");
                $glChk->execute([$activityId]);
                $existingGlId = $glChk->fetchColumn();
                if ($existingGlId) {
                    $glParts = [];
                    $glVals  = [];
                    foreach ($changedGuidelinesCols as $gCol => $gVal) {
                        $glParts[] = "`{$gCol}` = ?";
                        $glVals[]  = $gVal;
                    }
                    $glVals[] = $activityId;
                    $db->prepare("UPDATE guidelines SET " . implode(', ', $glParts) . " WHERE activity_id = ?")->execute($glVals);
                } else {
                    $hasGlExtraCols = false;
                    try {
                        $hasGlExtraCols = (bool)$db->query("SHOW COLUMNS FROM guidelines LIKE 'regular_awards'")->fetch();
                    } catch (\Throwable $e) {}
                    if ($hasGlExtraCols) {
                        $db->prepare("INSERT INTO guidelines (activity_id, mechanics, criteria, scoring_system, regular_awards, special_awards) VALUES (?, ?, ?, ?, ?, ?)")->execute([
                            $activityId,
                            $changedGuidelinesCols['mechanics'] ?? '',
                            $changedGuidelinesCols['criteria'] ?? '',
                            $changedGuidelinesCols['scoring_system'] ?? '',
                            $changedGuidelinesCols['regular_awards'] ?? '',
                            $changedGuidelinesCols['special_awards'] ?? '',
                        ]);
                    } else {
                        $db->prepare("INSERT INTO guidelines (activity_id, mechanics, criteria, scoring_system, special_awards) VALUES (?, ?, ?, ?, ?)")->execute([
                            $activityId,
                            $changedGuidelinesCols['mechanics'] ?? '',
                            $changedGuidelinesCols['criteria'] ?? '',
                            $changedGuidelinesCols['scoring_system'] ?? '',
                            $changedGuidelinesCols['special_awards'] ?? '',
                        ]);
                    }
                }
            }

            if (isset($mutatedTables['participants'])) {
                $existingDbRowsStmt = $db->prepare("SELECT * FROM activity_participants WHERE activity_id = ?");
                $existingDbRowsStmt->execute([$activityId]);
                $dbRowsByUid = [];
                foreach ($existingDbRowsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $dr) {
                    $kUid = trim((string)($dr['row_uid'] ?? '')) ?: ('ap_' . (int)$dr['id']);
                    $dbRowsByUid[$kUid] = $dr;
                }

                $keepUids = [];
                $rowNo = 1;
                $nowStr = date('Y-m-d H:i:s');
                foreach ($mutatedTables['participants'] as $mRow) {
                    if (isSyncTableRowBlank('participants', $mRow)) continue;
                    $rUid = $mRow['uid'];
                    $keepUids[$rUid] = true;
                    if (isset($dbRowsByUid[$rUid])) {
                        $db->prepare("UPDATE activity_participants SET row_no = ?, row_uid = ?, subject_section = ?, participants_count = ?, teacher_name = ?, updated_at = ? WHERE id = ? AND activity_id = ?")
                           ->execute([$rowNo++, $rUid, $mRow['section'], (int)$mRow['count'], $mRow['teacher'], $nowStr, (int)$dbRowsByUid[$rUid]['id'], $activityId]);
                    } else {
                        $db->prepare("INSERT INTO activity_participants (activity_id, row_no, row_uid, subject_section, participants_count, teacher_name, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                           ->execute([$activityId, $rowNo++, $rUid, $mRow['section'], (int)$mRow['count'], $mRow['teacher'], $nowStr, $nowStr]);
                    }
                }
                foreach ($dbRowsByUid as $oldUid => $oldRow) {
                    if (!isset($keepUids[$oldUid])) {
                        $db->prepare("DELETE FROM activity_participants WHERE id = ? AND activity_id = ?")
                           ->execute([(int)$oldRow['id'], $activityId]);
                    }
                }
            }

            // Persist mutated materials, program, schedules, manpower, kpi rows via unified reconciler
            foreach (['materials', 'program', 'schedules', 'manpower', 'kpi'] as $tblKey) {
                if (!isset($mutatedTables[$tblKey])) continue;
                $tMeta = $TABLE_SYNC_META[$tblKey];
                $rowsToWrite = [];
                $sortIdx = 0;
                foreach ($mutatedTables[$tblKey] as $mRow) {
                    if (isSyncTableRowBlank($tblKey, $mRow)) continue;
                    if ($tblKey === 'program') {
                        $mRow['time_slot'] = ($mRow['time_slot'] !== '') ? (function_exists('to24HourTime') ? to24HourTime($mRow['time_slot']) : $mRow['time_slot']) : null;
                        $mRow['sort_order'] = $sortIdx++;
                    } elseif ($tblKey === 'schedules') {
                        $mRow['sched_date'] = ($mRow['sched_date'] !== '') ? $mRow['sched_date'] : null;
                    }
                    $rowsToWrite[] = $mRow;
                }
                $delMap = [];
                foreach (array_keys($storedTables[$tMeta['del_key']] ?? []) as $dU) {
                    $delMap[$dU] = true;
                }
                reconcileDynamicTableRowsByUid(
                    $db,
                    $activityId,
                    $tMeta['db_table'],
                    $tMeta['prefix'],
                    $rowsToWrite,
                    $tMeta['cols'],
                    $delMap,
                    0,
                    [],
                    $uid,
                    true
                );
            }

            $tsStmt = $db->prepare("SELECT updated_at FROM activities WHERE id = ? LIMIT 1");
            $tsStmt->execute([$activityId]);
            $serverUpdatedAt = (string)$tsStmt->fetchColumn();
        }

        $db->commit();

        $otherEditors = array_values(array_filter($editors, static fn($e) => (int)($e['user_id'] ?? 0) !== $uid));
        $responseTables = [];
        foreach ($TABLE_SYNC_META as $tblKey => $tMeta) {
            $responseTables[$tblKey] = $storedTables[$tblKey] ?? [];
            $responseTables[$tMeta['del_key']] = $storedTables[$tMeta['del_key']] ?? new stdClass();
        }
        echo json_encode([
            'success'           => true,
            'revision'          => $newRev,
            'fields'            => $storedFields,
            'field_revs'        => $fieldRevs,
            'tables'            => $responseTables,
            'active_editors'    => $otherEditors,
            'server_updated_at' => $serverUpdatedAt,
        ]);
        exit;
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log("proposal-live-sync push error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Live sync push failed.']);
        exit;
    }
}

// Default: pull
$sinceRev    = (int)($params['since_revision'] ?? 0);
$activeField = trim((string)($params['active_field'] ?? ''));

$stmt = $db->prepare("SELECT * FROM proposal_live_sync WHERE sync_key = ? LIMIT 1");
$stmt->execute([$syncKey]);
$existing = $stmt->fetch(PDO::FETCH_ASSOC);

$editors     = pruneAndUpdateEditors($existing['active_editors_json'] ?? null, $uid, $uName, $user['role'] ?? 'faculty', $activeField);
$editorsJson = json_encode($editors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

if ($existing) {
    $db->prepare("UPDATE proposal_live_sync SET active_editors_json = ? WHERE sync_key = ?")->execute([$editorsJson, $syncKey]);
} else {
    $seeded = seedStateFromDatabase($db, $activityId, $ALLOWED_ACTIVITY_COLS, $GUIDELINES_TEXT_FIELDS);
    $initFieldsJson = json_encode($seeded['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $initTables = [
        '_field_revs' => new stdClass(),
        '_field_by'   => new stdClass(),
    ];
    foreach ($TABLE_SYNC_META as $tblKey => $tMeta) {
        $initTables[$tblKey] = $seeded[$tblKey] ?? [];
        $initTables[$tMeta['del_key']] = new stdClass();
    }
    $initTablesJson = json_encode($initTables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $db->prepare("INSERT IGNORE INTO proposal_live_sync (sync_key, activity_id, revision, fields_json, tables_json, active_editors_json) VALUES (?, ?, 1, ?, ?, ?)")
       ->execute([$syncKey, $activityId, $initFieldsJson, $initTablesJson, $editorsJson]);
    $stmt->execute([$syncKey]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
}

$curRev       = $existing ? (int)$existing['revision'] : 1;
$otherEditors = array_values(array_filter($editors, static fn($e) => (int)($e['user_id'] ?? 0) !== $uid));

$serverUpdatedAt = '';
if ($activityId > 0) {
    try {
        $tsStmt = $db->prepare("SELECT updated_at FROM activities WHERE id = ? LIMIT 1");
        $tsStmt->execute([$activityId]);
        $serverUpdatedAt = (string)$tsStmt->fetchColumn();
    } catch (\Throwable $e) {}
}

$storedFields = json_decode((string)($existing['fields_json'] ?? ''), true) ?: [];
$storedTables = json_decode((string)($existing['tables_json'] ?? ''), true) ?: [];
$hasChanges   = ($existing && $curRev > $sinceRev);

$pullTables = new stdClass();
if ($hasChanges) {
    // Ensure newly added table keys are populated from DB if missing in an older tables_json snapshot
    if ($activityId > 0) {
        $missingTblKey = false;
        foreach (array_keys($TABLE_SYNC_META) as $tk) {
            if (!array_key_exists($tk, $storedTables)) {
                $missingTblKey = true;
                break;
            }
        }
        if ($missingTblKey) {
            $seeded = seedStateFromDatabase($db, $activityId, $ALLOWED_ACTIVITY_COLS, $GUIDELINES_TEXT_FIELDS);
            foreach (array_keys($TABLE_SYNC_META) as $tk) {
                if (!array_key_exists($tk, $storedTables)) {
                    $storedTables[$tk] = $seeded[$tk] ?? [];
                }
            }
            foreach ($seeded['fields'] as $sFk => $sVal) {
                if (!array_key_exists($sFk, $storedFields)) {
                    $storedFields[$sFk] = $sVal;
                }
            }
        }
    }
    $pullTables = [];
    foreach ($TABLE_SYNC_META as $tblKey => $tMeta) {
        $pullTables[$tblKey] = $storedTables[$tblKey] ?? [];
        $pullTables[$tMeta['del_key']] = $storedTables[$tMeta['del_key']] ?? new stdClass();
    }
}

echo json_encode([
    'success'           => true,
    'revision'          => $curRev,
    'has_changes'       => $hasChanges,
    'last_updated_by'   => (int)($existing['last_updated_by'] ?? 0),
    'last_updated_name' => (string)($existing['last_updated_name'] ?? ''),
    'fields'            => $hasChanges ? $storedFields : new stdClass(),
    'field_revs'        => $hasChanges ? ($storedTables['_field_revs'] ?? new stdClass()) : new stdClass(),
    'field_by'          => $hasChanges ? ($storedTables['_field_by'] ?? new stdClass()) : new stdClass(),
    'tables'            => $pullTables,
    'active_editors'    => $otherEditors,
    'server_updated_at' => $serverUpdatedAt,
]);
exit;
