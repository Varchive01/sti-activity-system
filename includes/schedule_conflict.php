<?php
/**
 * schedule_conflict.php
 *
 * Rule-Based Schedule Conflict Detection Module.
 * Completely deterministic and independent of any external AI services.
 *
 * Conflict Detection Rules:
 * 1. Venue Matching: Compares normalized venue names (case-insensitive, trimmed).
 * 2. Date Matching: Compares activity date (YYYY-MM-DD).
 * 3. Exact Mathematical Time Overlap:
 *    Two activities in the same venue on the same date conflict IF AND ONLY IF:
 *    (proposed_start < existing_end) AND (proposed_end > existing_start).
 *    Activities on the same date with NON-OVERLAPPING times (e.g. 08:00–12:00 vs 13:00–17:00)
 *    are NOT conflicts and are fully permitted.
 * 4. Time Interval Integrity:
 *    End Time must be strictly later than Start Time.
 * 5. Rule-Based Alternative Slot Generation:
 *    Calculates available time windows deterministically across campus venues and adjacent days.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

/**
 * Normalizes campus venue names and common aliases so variations such as
 * "STI Marikina AVR", "STI AVR", "AVR", and "Audio Visual Room" match accurately.
 */
function normalizeCampusVenueKey(string $venue): string
{
    $clean = strtolower(trim($venue));
    if ($clean === '') {
        return '';
    }
    $clean = preg_replace('/[^a-z0-9]+/', ' ', $clean);
    $clean = trim(preg_replace('/\s+/', ' ', (string)$clean));
    $clean = preg_replace('/^(?:sti\s+college\s+marikina|sti\s+marikina|sti)\s+/', '', $clean);
    $clean = trim((string)$clean);

    if (in_array($clean, ['avr', 'audio visual room', 'audiovisual room', 'avr room'], true)) {
        return 'avr';
    }
    if (in_array($clean, ['gym', 'gymnasium', 'covered court'], true)) {
        return 'gymnasium';
    }
    if (in_array($clean, ['audi', 'auditorium'], true)) {
        return 'auditorium';
    }
    if (in_array($clean, ['mph', 'multi purpose hall', 'multipurpose hall'], true)) {
        return 'multipurpose_hall';
    }
    if (preg_match('/^(?:computer\s+lab(?:oratory)?|comlab)(?:\s+(\d+))?$/', $clean, $m)) {
        return 'computer_lab' . (!empty($m[1]) ? '_' . $m[1] : '');
    }
    if (preg_match('/^(?:rm|room)\s+(\d+[a-z]?)$/', $clean, $m)) {
        return 'room_' . $m[1];
    }

    return $clean;
}

/**
 * Checks safely whether activities.end_date exists on this database.
 */
function hasActivitiesEndDateColumn(PDO $db): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $col = $db->query("SHOW COLUMNS FROM activities LIKE 'end_date'")->fetch(PDO::FETCH_ASSOC);
        $cached = !empty($col);
    } catch (\Throwable $e) {
        $cached = false;
    }
    return $cached;
}

/**
 * Finds the first overlapping approved activity matching the normalized venue
 * across a single-day or multi-day date span.
 */
function findMatchingScheduleConflict(
    PDO $db,
    string $proposedVenue,
    string $startDate,
    string $endDate,
    string $startTime,
    string $endTime,
    int $excludeActivityId = 0
): ?array {
    $targetKey = normalizeCampusVenueKey($proposedVenue);
    if ($targetKey === '') {
        return null;
    }

    $hasArchived  = function_exists('hasActivityArchiveColumn') ? hasActivityArchiveColumn($db) : false;
    $archivedCond = $hasArchived ? " AND (is_archived IS NULL OR is_archived = 0)" : "";
    $hasEndDate   = hasActivitiesEndDateColumn($db);
    $dateCond     = $hasEndDate
        ? "event_date <= :proposed_end_date AND COALESCE(NULLIF(end_date, ''), event_date) >= :proposed_start_date"
        : "event_date = :proposed_start_date";

    $sql = "SELECT id, title, event_date, " . ($hasEndDate ? "COALESCE(NULLIF(end_date, ''), event_date) AS end_date," : "event_date AS end_date,") . " start_time, end_time, venue
            FROM activities
            WHERE status = 'approved'
              AND {$dateCond}
              AND start_time < :proposed_end
              AND end_time > :proposed_start
              AND id != :exclude_id
              {$archivedCond}
            ORDER BY event_date ASC, start_time ASC";

    $params = [
        ':proposed_start_date' => $startDate,
        ':proposed_end'        => $endTime,
        ':proposed_start'      => $startTime,
        ':exclude_id'          => $excludeActivityId,
    ];
    if ($hasEndDate) {
        $params[':proposed_end_date'] = $endDate;
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        if (normalizeCampusVenueKey((string)($row['venue'] ?? '')) === $targetKey) {
            return $row;
        }
    }
    return null;
}

/**
 * Checks if a proposed activity schedule conflicts with any approved or scheduled activity.
 * 100% deterministic rule-based evaluation.
 *
 * @param string $proposedVenue
 * @param string $proposedDate      YYYY-MM-DD
 * @param string $proposedStartTime HH:MM or HH:MM:SS
 * @param string $proposedEndTime   HH:MM or HH:MM:SS
 * @param int    $excludeActivityId Used in edit mode to prevent conflict with itself
 * @param string $proposedEndDate   Optional YYYY-MM-DD end date for multi-day events
 * @return array
 */
function checkScheduleConflict(
    string $proposedVenue,
    string $proposedDate,
    string $proposedStartTime,
    string $proposedEndTime,
    int $excludeActivityId = 0,
    string $proposedEndDate = ''
): array {
    $db = getDB();

    $proposedVenue   = trim($proposedVenue);
    $proposedDate    = trim($proposedDate);
    $proposedEndDate = trim($proposedEndDate) !== '' ? trim($proposedEndDate) : $proposedDate;
    $proposedStart   = trim($proposedStartTime);
    $proposedEnd     = trim($proposedEndTime);

    // Rule 1: Validate required fields
    if ($proposedVenue === '' || $proposedDate === '' || $proposedStart === '' || $proposedEnd === '') {
        return [
            'conflict'       => false,
            'is_preliminary' => true,
            'message'        => 'Required scheduling fields are incomplete.'
        ];
    }

    // Rule 1b: Validate multi-day date order
    if ($proposedEndDate < $proposedDate) {
        return [
            'conflict'   => true,
            'error_type' => 'invalid_date_range',
            'message'    => 'End Date cannot be earlier than Start Date.',
            'conflicting_activity' => [
                'title'      => 'Invalid Date Sequence',
                'event_date' => $proposedDate,
                'end_date'   => $proposedEndDate,
                'start_time' => $proposedStart,
                'end_time'   => $proposedEnd,
                'venue'      => $proposedVenue
            ],
            'alternatives' => []
        ];
    }

    // Rule 2: Validate start time vs end time & campus hours (06:00 - 20:00)
    if (function_exists('validateScheduleTimeRange')) {
        $timeRangeRes = validateScheduleTimeRange($proposedStart, $proposedEnd, true);
        if (!$timeRangeRes['valid']) {
            $errCode = $timeRangeRes['code'] ?? 'invalid_order';
            return [
                'conflict'     => true,
                'error_type'   => 'invalid_time_range',
                'code'         => $errCode,
                'message'      => $timeRangeRes['error'] ?? 'Events must be scheduled between 6:00 AM and 8:00 PM with End Time later than Start Time.',
                'conflicting_activity' => [
                    'title'      => ($errCode === 'out_of_hours') ? 'Outside Allowed Hours (6:00 AM – 8:00 PM)' : 'Invalid Time Sequence',
                    'event_date' => $proposedDate,
                    'start_time' => $proposedStart,
                    'end_time'   => $proposedEnd,
                    'venue'      => $proposedVenue
                ],
                'alternatives' => []
            ];
        }
    } else {
        $sMins = function_exists('parseTimeToMinutes') ? parseTimeToMinutes($proposedStart) : null;
        $eMins = function_exists('parseTimeToMinutes') ? parseTimeToMinutes($proposedEnd) : null;

        if ($sMins === null || $eMins === null || $eMins <= $sMins || $sMins < 360 || $eMins > 1200) {
            return [
                'conflict'     => true,
                'error_type'   => 'invalid_time_range',
                'message'      => 'Events must be scheduled between 6:00 AM and 8:00 PM with End Time later than Start Time.',
                'conflicting_activity' => [
                    'title'      => 'Invalid Time Sequence',
                    'event_date' => $proposedDate,
                    'start_time' => $proposedStart,
                    'end_time'   => $proposedEnd,
                    'venue'      => $proposedVenue
                ],
                'alternatives' => []
            ];
        }
    }

    // Rule 3: Query database for overlapping approved activities sharing the normalized venue
    $conflict = findMatchingScheduleConflict(
        $db,
        $proposedVenue,
        $proposedDate,
        $proposedEndDate,
        $proposedStart,
        $proposedEnd,
        $excludeActivityId
    );

    // If no time overlap in this venue on this date window, there is NO conflict
    if (!$conflict) {
        return [
            'conflict'               => false,
            'is_preliminary'         => false,
            'availability_confirmed' => true,
            'message'                => 'Schedule is available.'
        ];
    }

    // Rule 4: If conflict detected, find deterministic alternative slots
    $alternatives = getDeterministicAlternativeSlots(
        $db,
        $proposedVenue,
        $proposedDate,
        $proposedStart,
        $proposedEnd,
        $excludeActivityId,
        $proposedEndDate
    );

    return [
        'conflict'             => true,
        'rule_based'           => true,
        'conflicting_activity' => [
            'title'      => $conflict['title'],
            'event_date' => $conflict['event_date'],
            'start_time' => date('g:i A', strtotime($conflict['start_time'])),
            'end_time'   => date('g:i A', strtotime($conflict['end_time'])),
            'venue'      => $conflict['venue']
        ],
        'alternatives'         => $alternatives,
        'message'              => sprintf(
            'Schedule conflict: Venue "%s" is already booked by "%s" from %s to %s on %s.',
            $conflict['venue'],
            $conflict['title'],
            date('g:i A', strtotime($conflict['start_time'])),
            date('g:i A', strtotime($conflict['end_time'])),
            date('F j, Y', strtotime($conflict['event_date']))
        )
    ];
}

/**
 * Deterministic rule-based alternative slot generator.
 * Zero external AI calls. Computes open slots based on school operating guidelines.
 *
 * @param PDO    $db
 * @param string $venue
 * @param string $date
 * @param string $startTime
 * @param string $endTime
 * @param int    $excludeActivityId
 * @return array
 */
function getDeterministicAlternativeSlots(
    PDO $db,
    string $venue,
    string $date,
    string $startTime,
    string $endTime,
    int $excludeActivityId,
    string $endDate = ''
): array {
    $alternatives = [];
    $endDate = trim($endDate) !== '' ? trim($endDate) : $date;
    $venueKey = normalizeCampusVenueKey($venue);

    $commonVenues = ['Gymnasium', 'Auditorium', 'AVR', 'STI Multi-Purpose Hall'];

    // Strategy 1: Other campus venues on the exact same date window and time
    foreach ($commonVenues as $v) {
        if (normalizeCampusVenueKey($v) === $venueKey) {
            continue;
        }

        if (findMatchingScheduleConflict($db, $v, $date, $endDate, $startTime, $endTime, $excludeActivityId) === null) {
            $alternatives[] = [
                'date'       => $date,
                'end_date'   => $endDate,
                'start_time' => date('H:i', strtotime($startTime)),
                'end_time'   => date('H:i', strtotime($endTime)),
                'venue'      => $v,
                'reason'     => 'Available at ' . $v . ' on the same date and time'
            ];
            if (count($alternatives) >= 3) {
                return $alternatives;
            }
        }
    }

    // Strategy 2: Shifted time windows on the same date range and same venue
    $shifts = [7200, -7200, 10800, -10800, 14400]; // 2h, -2h, 3h, -3h, 4h
    $duration = strtotime($endTime) - strtotime($startTime);

    foreach ($shifts as $shift) {
        $candStart = date('H:i', strtotime($startTime) + $shift);
        $candEnd   = date('H:i', strtotime($candStart) + $duration);

        // Ensure reasonable event operating hours (06:00 to 20:00)
        if (strtotime($candStart) < strtotime('06:00') || strtotime($candEnd) > strtotime('20:00') || $candStart >= $candEnd) {
            continue;
        }

        if (findMatchingScheduleConflict($db, $venue, $date, $endDate, $candStart, $candEnd, $excludeActivityId) === null) {
            $alternatives[] = [
                'date'       => $date,
                'end_date'   => $endDate,
                'start_time' => $candStart,
                'end_time'   => $candEnd,
                'venue'      => $venue,
                'reason'     => 'Available time slot on the same date at ' . $venue
            ];
            if (count($alternatives) >= 3) {
                return $alternatives;
            }
        }
    }

    // Strategy 3: Next consecutive open weekdays (+1 to +7 days, excluding Sunday)
    $spanDays = max(0, (int)round((strtotime($endDate) - strtotime($date)) / 86400));
    for ($i = 1; $i <= 7; $i++) {
        $candDate    = date('Y-m-d', strtotime($date . " +{$i} days"));
        $candEndDate = $spanDays > 0 ? date('Y-m-d', strtotime($candDate . " +{$spanDays} days")) : $candDate;
        if (date('N', strtotime($candDate)) === '7') { // Skip Sunday maintenance
            continue;
        }

        if (findMatchingScheduleConflict($db, $venue, $candDate, $candEndDate, $startTime, $endTime, $excludeActivityId) === null) {
            $alternatives[] = [
                'date'       => $candDate,
                'end_date'   => $candEndDate,
                'start_time' => date('H:i', strtotime($startTime)),
                'end_time'   => date('H:i', strtotime($endTime)),
                'venue'      => $venue,
                'reason'     => 'Available on ' . date('l, M j', strtotime($candDate)) . ' at ' . $venue
            ];
            if (count($alternatives) >= 3) {
                break;
            }
        }
    }

    return $alternatives;
}

