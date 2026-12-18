<?php
/**
 * includes/reviewer-calendar-helper.php
 *
 * Shared status configuration, SQL scope filtering, and toolbar filter renderer
 * for reviewer Activity Calendars (admin1, admin2, dean).
 */

if (!function_exists('getReviewerCalendarStatusConfig')) {
    function getReviewerCalendarStatusConfig(): array
    {
        return [
            'submitted'              => ['color' => '#B45309', 'bg' => '#FEF3C7', 'label' => 'Submitted'],
            'resubmitted'            => ['color' => '#D97706', 'bg' => '#FEF3C7', 'label' => 'Resubmitted'],
            'under_review'           => ['color' => '#4338CA', 'bg' => '#E0E7FF', 'label' => 'Under Review'],
            'endorsed'               => ['color' => '#0F766E', 'bg' => '#CCFBF1', 'label' => 'Endorsed'],
            'pending_final_approval' => ['color' => '#9333EA', 'bg' => '#F3E8FF', 'label' => 'Final Review'],
            'returned_for_revision'  => ['color' => '#C2410C', 'bg' => '#FFEDD5', 'label' => 'For Revision'],
            'rejected'               => ['color' => '#B91C1C', 'bg' => '#FEE2E2', 'label' => 'Rejected'],
            'approved'               => ['color' => '#15803D', 'bg' => '#DCFCE7', 'label' => 'Approved'],
            'ongoing'                => ['color' => '#0284C7', 'bg' => '#E0F2FE', 'label' => 'Ongoing'],
            'completed'              => ['color' => '#7C3AED', 'bg' => '#EDE9FE', 'label' => 'Completed'],
        ];
    }
}

if (!function_exists('getReviewerCalendarFilterOptions')) {
    function getReviewerCalendarFilterOptions(): array
    {
        return [
            'all'                   => 'All Proposal Statuses',
            'pending_review'        => 'Pending / In Review',
            'returned_for_revision' => 'Returned for Revision',
            'approved'              => 'Approved',
            'ongoing'               => 'Ongoing',
            'completed'             => 'Completed',
            'rejected'              => 'Rejected',
        ];
    }
}

if (!function_exists('getReviewerCalendarLegend')) {
    function getReviewerCalendarLegend(): array
    {
        return [
            'Submitted'    => ['color' => '#B45309', 'bg' => '#FEF3C7'],
            'Under Review' => ['color' => '#4338CA', 'bg' => '#E0E7FF'],
            'Endorsed'     => ['color' => '#0F766E', 'bg' => '#CCFBF1'],
            'Final Review' => ['color' => '#9333EA', 'bg' => '#F3E8FF'],
            'For Revision' => ['color' => '#C2410C', 'bg' => '#FFEDD5'],
            'Approved'     => ['color' => '#15803D', 'bg' => '#DCFCE7'],
            'Ongoing'      => ['color' => '#0284C7', 'bg' => '#E0F2FE'],
            'Completed'    => ['color' => '#7C3AED', 'bg' => '#EDE9FE'],
            'Rejected'     => ['color' => '#B91C1C', 'bg' => '#FEE2E2'],
        ];
    }
}

if (!function_exists('resolveReviewerCalendarStatus')) {
    function resolveReviewerCalendarStatus(string $rawStatus, string $eventDate, ?string $endDate = null): string
    {
        $st = strtolower(trim($rawStatus));
        if ($st === 'pending_dean_approval') {
            return 'pending_final_approval';
        }
        if ($st === 'approved') {
            $today = date('Y-m-d');
            $end   = !empty($endDate) ? $endDate : $eventDate;
            if ($today >= $eventDate && $today <= $end) {
                return 'ongoing';
            }
            return 'approved';
        }
        $cfg = getReviewerCalendarStatusConfig();
        return isset($cfg[$st]) ? $st : 'submitted';
    }
}

if (!function_exists('buildReviewerCalendarWhereSql')) {
    function buildReviewerCalendarWhereSql(string $role, string $statusFilter): string
    {
        $clauses = ["a.status != 'draft'"];

        if ($role === 'admin1') {
            $clauses[] = "(a.status IN ('approved', 'ongoing', 'completed') OR a.source = 'student_org')";
        } elseif ($role === 'admin2') {
            $clauses[] = "(
                a.status IN ('approved', 'ongoing', 'completed', 'endorsed', 'pending_final_approval', 'pending_dean_approval')
                OR (a.source = 'faculty' AND a.status IN ('submitted', 'under_review', 'resubmitted'))
                OR (
                    a.status IN ('returned_for_revision', 'rejected')
                    AND EXISTS (
                        SELECT 1 FROM approval_logs al
                        JOIN users u_rev ON al.reviewer_id = u_rev.id
                        WHERE al.activity_id = a.id AND u_rev.role IN ('admin2', 'dean')
                    )
                )
            )";
        }

        switch ($statusFilter) {
            case 'pending_review':
                $clauses[] = "a.status IN ('submitted', 'under_review', 'resubmitted', 'endorsed', 'pending_final_approval', 'pending_dean_approval')";
                break;
            case 'returned_for_revision':
                $clauses[] = "a.status = 'returned_for_revision'";
                break;
            case 'approved':
                $clauses[] = "a.status = 'approved' AND NOT (CURDATE() BETWEEN a.event_date AND COALESCE(a.end_date, a.event_date))";
                break;
            case 'ongoing':
                $clauses[] = "(a.status = 'ongoing' OR (a.status = 'approved' AND CURDATE() BETWEEN a.event_date AND COALESCE(a.end_date, a.event_date)))";
                break;
            case 'completed':
                $clauses[] = "a.status = 'completed'";
                break;
            case 'rejected':
                $clauses[] = "a.status = 'rejected'";
                break;
        }

        return implode(' AND ', $clauses);
    }
}

if (!function_exists('getReviewerCalendarEventUrl')) {
    function getReviewerCalendarEventUrl(string $role, int $activityId, string $rawStatus, string $source): string
    {
        $st  = strtolower(trim($rawStatus));
        $src = strtolower(trim($source));

        if ($role === 'admin1' && $src === 'student_org' && in_array($st, ['submitted', 'under_review', 'resubmitted'], true)) {
            return BASE_URL . '/admin1/review.php?id=' . $activityId;
        }
        if ($role === 'admin2' && ($st === 'endorsed' || ($src === 'faculty' && in_array($st, ['submitted', 'under_review', 'resubmitted'], true)))) {
            return BASE_URL . '/admin2/review.php?id=' . $activityId;
        }
        if ($role === 'dean' && in_array($st, ['pending_final_approval', 'pending_dean_approval'], true)) {
            return BASE_URL . '/dean/review.php?id=' . $activityId;
        }
        return BASE_URL . '/' . $role . '/view-activity.php?id=' . $activityId . '&from=calendar';
    }
}

if (!function_exists('renderReviewerCalendarStatusFilter')) {
    function renderReviewerCalendarStatusFilter(int $month, int $year, string $statusFilter): string
    {
        $options = getReviewerCalendarFilterOptions();
        $html = '<form method="GET" class="cal-status-filter-form" style="display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap;">'
              . '<input type="hidden" name="month" value="' . (int)$month . '">'
              . '<input type="hidden" name="year" value="' . (int)$year . '">'
              . '<label for="calStatusFilter" style="font-size:0.84rem;font-weight:700;color:var(--text-muted);margin:0;">Status:</label>'
              . '<select id="calStatusFilter" name="status" class="form-control cal-status-select" style="height:38px;min-width:min(175px, 100%);font-size:0.85rem;padding:4px 10px;" onchange="this.form.submit()">';
        foreach ($options as $val => $lbl) {
            $sel = ($statusFilter === $val) ? ' selected' : '';
            $html .= '<option value="' . htmlspecialchars($val) . '"' . $sel . '>' . htmlspecialchars($lbl) . '</option>';
        }
        $html .= '</select></form>';
        return $html;
    }
}
