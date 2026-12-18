<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
requireRole('faculty', 'program_head');
$user = currentUser();
$db   = getDB();

$month = (int)($_GET['month'] ?? date('n'));
$year  = (int)($_GET['year']  ?? date('Y'));
$statusFilter = trim((string)($_GET['status'] ?? 'all'));
if (!in_array($statusFilter, ['all', 'approved', 'ongoing', 'completed'], true)) {
  $statusFilter = 'all';
}
if ($month < 1) {
  $month = 12;
  $year--;
}
if ($month > 12) {
  $month = 1;
  $year++;
}

$prevMonth = $month - 1;
$prevYear = $year;
if ($prevMonth < 1) {
  $prevMonth = 12;
  $prevYear--;
}
$nextMonth = $month + 1;
$nextYear = $year;
if ($nextMonth > 12) {
  $nextMonth = 1;
  $nextYear++;
}

// Unified Campus Activity Calendar: displays Approved, Ongoing, and Completed events identically for all users
$events = $db->prepare("
    SELECT a.id, a.title, a.event_date, a.end_date, a.start_time, a.end_time, a.status, a.venue, a.source, a.description, a.target_participants, a.faculty_id, u.name as faculty_name
    FROM activities a
    JOIN users u ON a.faculty_id = u.id
    WHERE a.status IN ('approved', 'ongoing', 'completed')
      AND MONTH(a.event_date) = ? AND YEAR(a.event_date) = ?
    ORDER BY a.event_date ASC
");
$events->execute([$month, $year]);

if (!function_exists('resolveCalendarStatus')) {
  function resolveCalendarStatus($rawStatus, $eventDate, $endDate = null) {
    if ($rawStatus === 'completed') {
      return 'completed';
    }
    if ($rawStatus === 'ongoing') {
      return 'ongoing';
    }
    $today = date('Y-m-d');
    $end = !empty($endDate) ? $endDate : $eventDate;
    if ($today >= $eventDate && $today <= $end) {
      return 'ongoing';
    }
    return 'approved';
  }
}

// Upcoming events list (strictly approved & ongoing upcoming activities, sorted chronologically)
$upcomingList = getCalendarUpcomingEvents($db, 8);
$monthEvents = [];
foreach ($events->fetchAll() as $e) {
  $resolved = resolveCalendarStatus($e['status'], $e['event_date'], $e['end_date'] ?? null);
  if ($statusFilter !== 'all' && $resolved !== $statusFilter) {
    continue;
  }
  $day = (int)date('j', strtotime($e['event_date']));
  $monthEvents[$day][] = $e;
}

$daysInMonth    = cal_days_in_month(CAL_GREGORIAN, $month, $year);
$firstDayOfWeek = (int)date('w', mktime(0, 0, 0, $month, 1, $year));
$monthName      = date('F Y', mktime(0, 0, 0, $month, 1, $year));

$statusConfig = [
  'approved'  => ['color' => '#15803D', 'bg' => '#DCFCE7', 'label' => 'Approved'],
  'ongoing'   => ['color' => '#0284C7', 'bg' => '#E0F2FE', 'label' => 'Ongoing'],
  'completed' => ['color' => '#7C3AED', 'bg' => '#EDE9FE', 'label' => 'Completed'],
];

// Unified Legend entries: Approved (Green), Ongoing (Blue), Completed (Purple)
$legend = [
  'Approved'  => ['color' => '#15803D', 'bg' => '#DCFCE7'],
  'Ongoing'   => ['color' => '#0284C7', 'bg' => '#E0F2FE'],
  'Completed' => ['color' => '#7C3AED', 'bg' => '#EDE9FE'],
];

$today      = (int)date('j');
$todayMonth = (int)date('n');
$todayYear  = (int)date('Y');
?>
<!DOCTYPE html>
<html lang="en">

<head>
<?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Calendar – STI Activity System</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <style>
    /* Right Sidebar */
    .cal-sidebar .card {
      margin-bottom: 16px;
    }

    .cal-sidebar .card-header h2 {
      font-size: .85rem;
      color: var(--text-main);
    }

    /* Upcoming events */
    .upcoming-item {
      display: flex;
      gap: 12px;
      padding: 10px 0;
      border-bottom: 1px solid var(--border);
      cursor: pointer;
      transition: background .12s, opacity .12s;
    }

    .upcoming-item:last-child {
      border-bottom: none;
    }

    .upcoming-item:hover {
      opacity: .85;
    }

    .upcoming-date-box {
      text-align: center;
      min-width: 38px;
      flex-shrink: 0;
    }

    .upcoming-date-box .month {
      font-size: .6rem;
      font-weight: 700;
      text-transform: uppercase;
      color: var(--text-muted);
    }

    .upcoming-date-box .day {
      font-size: 1.2rem;
      font-weight: 800;
      color: var(--text-main);
      line-height: 1;
    }

    .upcoming-info {
      flex: 1;
      min-width: 0;
    }

    .upcoming-title {
      font-size: var(--font-sm, .86rem);
      font-weight: 600;
      color: var(--text-main);
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .upcoming-meta {
      font-size: var(--font-xs, .78rem);
      color: var(--text-muted);
      margin-top: 2px;
    }

    .status-chip {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 2px 8px;
      border-radius: 12px;
      font-size: .76rem;
      font-weight: 700;
    }

    /* Event detail popup */
    .event-popup {
      display: none;
      position: fixed;
      z-index: 500;
      background: var(--bg-card);
      border-radius: 12px;
      box-shadow: var(--shadow-lg);
      padding: 20px;
      width: min(320px, calc(100vw - 24px));
      max-width: calc(100vw - 24px);
      border: 1px solid var(--border);
    }

    .event-popup.open {
      display: block;
    }

    .event-popup-header {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      margin-bottom: 12px;
    }

    .event-popup-title {
      font-size: .88rem;
      font-weight: 700;
      color: var(--text-main);
      flex: 1;
    }

    .event-popup-close {
      background: none;
      border: none;
      cursor: pointer;
      color: var(--text-muted);
      font-size: 1rem;
      line-height: 1;
      padding: 0 0 0 8px;
      transition: color .12s;
    }

    .event-popup-close:hover {
      color: var(--text-main);
    }

    .event-popup-row {
      display: flex;
      gap: 8px;
      align-items: flex-start;
      margin-bottom: 8px;
      font-size: .78rem;
      color: var(--text-secondary);
    }

    .event-popup-row svg {
      width: 14px;
      height: 14px;
      flex-shrink: 0;
      margin-top: 1px;
      color: var(--text-muted);
    }

    .event-popup-actions {
      display: flex;
      gap: 8px;
      margin-top: 14px;
    }

    .popup-btn {
      flex: 1;
      padding: 7px;
      border-radius: 8px;
      font-size: .75rem;
      font-weight: 700;
      cursor: pointer;
      border: none;
      text-align: center;
      text-decoration: none;
      display: inline-block;
      transition: opacity .15s;
    }

    .popup-btn:hover {
      opacity: .85;
    }

    .popup-btn.primary {
      background: var(--sti-blue);
      color: #fff;
    }

    .popup-btn.ghost {
      background: var(--border-light);
      color: var(--text-main);
      border: 1px solid var(--border);
    }

    /* Dark Theme Specific Refinements for Activity Calendar */
    [data-theme="dark"] .cal-day-name {
      background: var(--bg-card-elevated);
      color: var(--text-muted);
    }

    [data-theme="dark"] .cal-cell {
      background: var(--bg-card);
    }

    [data-theme="dark"] .cal-cell:hover {
      background: var(--bg-card-elevated);
    }

    [data-theme="dark"] .cal-cell.other-month {
      background: rgba(0, 0, 0, 0.22);
    }

    [data-theme="dark"] .cal-cell.other-month .day-num {
      color: var(--text-muted);
      opacity: 0.35;
    }

    [data-theme="dark"] .cal-cell.today {
      background: var(--bg-card);
    }

    [data-theme="dark"] .cal-more:hover {
      background: var(--border-light);
      color: var(--text-main);
    }

    [data-theme="dark"] .mini-day.has-event {
      color: var(--sti-blue-hover);
    }

    [data-theme="dark"] .upcoming-item:hover {
      background: rgba(255, 255, 255, 0.03);
    }
  </style>
</head>

<body class="theme-faculty">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Activity Calendar</div>
      <div class="topbar-right">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <!-- User Profile Control -->
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>
    <div class="content">

      <div class="cal-layout">

        <!-- Main Calendar -->
        <div class="cal-main-col">
          <!-- Toolbar -->
          <div class="cal-toolbar" style="flex-wrap:wrap; gap:10px;">
            <div class="cal-nav">
              <a href="?month=<?= $prevMonth ?>&year=<?= $prevYear ?>&status=<?= urlencode($statusFilter) ?>" class="cal-nav-btn" title="Previous month">&#8249;</a>
              <a href="?month=<?= $nextMonth ?>&year=<?= $nextYear ?>&status=<?= urlencode($statusFilter) ?>" class="cal-nav-btn" title="Next month">&#8250;</a>
              <span class="cal-month-title"><?= $monthName ?></span>
            </div>
            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
              <form method="GET" style="display:inline-flex; align-items:center; gap:8px; margin:0; flex:0 0 auto; max-width:100%;">
                <input type="hidden" name="month" value="<?= $month ?>">
                <input type="hidden" name="year" value="<?= $year ?>">
                <label for="facultyCalStatusFilter" style="font-size:0.84rem; font-weight:700; color:var(--text-muted); margin:0; flex-shrink:0;">Status:</label>
                <select id="facultyCalStatusFilter" name="status" onchange="this.form.submit()" class="form-control" style="height:38px; padding:4px 36px 4px 10px; font-size:0.85rem; border-radius:8px; width:168px; max-width:100%; flex:0 0 auto;">
                  <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>All Statuses</option>
                  <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
                  <option value="ongoing" <?= $statusFilter === 'ongoing' ? 'selected' : '' ?>>Ongoing</option>
                  <option value="completed" <?= $statusFilter === 'completed' ? 'selected' : '' ?>>Completed</option>
                </select>
              </form>
              <a href="?month=<?= date('n') ?>&year=<?= date('Y') ?>&status=<?= urlencode($statusFilter) ?>" class="cal-today-btn" style="flex:0 0 auto;">Today</a>
            </div>
          </div>

          <!-- Grid -->
          <div class="cal-grid-scroll">
            <div class="cal-grid">
            <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $d): ?>
              <div class="cal-day-name"><?= $d ?></div>
            <?php endforeach; ?>

            <?php
            for ($i = 0; $i < $firstDayOfWeek; $i++) echo '<div class="cal-cell other-month"></div>';
            for ($day = 1; $day <= $daysInMonth; $day++):
              $isToday = ($day === $today && $month === $todayMonth && $year === $todayYear);
              $dayEvents = $monthEvents[$day] ?? [];
              $maxShow = 3;
              $extra   = max(0, count($dayEvents) - $maxShow);
            ?>
              <div class="cal-cell <?= $isToday ? 'today' : '' ?>" id="cell-<?= $day ?>">
                <div class="day-num"><?= $day ?></div>
                <?php foreach (array_slice($dayEvents, 0, $maxShow) as $ev):
                  $resolvedStatus   = resolveCalendarStatus($ev['status'], $ev['event_date'], $ev['end_date'] ?? null);
                  $cfg              = $statusConfig[$resolvedStatus] ?? $statusConfig['approved'];
                  $dateFormatted    = date('F j, Y', strtotime($ev['event_date']));
                  $endDateFormatted = (!empty($ev['end_date']) && $ev['end_date'] !== $ev['event_date']) ? date('F j, Y', strtotime($ev['end_date'])) : '';
                  $timeFormatted    = '';
                  if (!empty($ev['start_time'])) {
                    $timeFormatted = date('g:i A', strtotime($ev['start_time']));
                    if (!empty($ev['end_time'])) {
                      $timeFormatted .= ' – ' . date('g:i A', strtotime($ev['end_time']));
                    }
                  }
                  $eventJson = htmlspecialchars(json_encode([
                    'id'            => (int)$ev['id'],
                    'title'         => $ev['title'],
                    'date'          => $dateFormatted,
                    'endDate'       => $endDateFormatted,
                    'time'          => $timeFormatted,
                    'venue'         => $ev['venue'] ?? 'Campus Venue',
                    'status'        => $cfg['label'],
                    'statusColor'   => $cfg['color'],
                    'statusBg'      => $cfg['bg'],
                    'category'      => ucfirst(str_replace('_', ' ', $ev['source'] ?? 'Faculty Activity')),
                    'categoryColor' => $cfg['color'],
                    'categoryBg'    => $cfg['bg'],
                    'proponent'     => $ev['faculty_name'] ?? 'Faculty Proponent',
                    'visibility'    => 'STI College',
                    'description'   => $ev['description'] ?? '',
                    'viewUrl'       => BASE_URL . '/faculty/proposal-view.php?id=' . (int)$ev['id'] . '&from=calendar',
                    'editUrl'       => null,
                    'canDelete'     => false
                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP), ENT_QUOTES, 'UTF-8');
                ?>
                  <div class="cal-event"
                    data-status="<?= $resolvedStatus ?>"
                    title="<?= htmlspecialchars($ev['title']) ?>"
                    style="background:<?= $cfg['bg'] ?>;color:<?= $cfg['color'] ?>;"
                    data-event='<?= $eventJson ?>'
                    onclick="handleCalendarEventClick(this, event)">
                    <div class="cal-event-dot" style="background:<?= $cfg['color'] ?>"></div>
                    <span class="cal-event-text"><?= htmlspecialchars($ev['title']) ?></span>
                  </div>
                <?php endforeach; ?>
                <?php if ($extra > 0): ?>
                  <div class="cal-more" onclick="event.stopPropagation();">+<?= $extra ?> more</div>
                <?php endif; ?>
              </div>
            <?php endfor; ?>

            <?php
            $trailing = (7 - (($firstDayOfWeek + $daysInMonth) % 7)) % 7;
            for ($i = 0; $i < $trailing; $i++) echo '<div class="cal-cell other-month"></div>';
            ?>
            </div>
          </div>

          <!-- Legend (clickable status filters) -->
          <div class="cal-legend">
            <?php foreach ($legend as $label => $cfg):
              $slug = strtolower($label);
              $targetStatus = ($statusFilter === $slug) ? 'all' : $slug;
              $isActiveFilter = ($statusFilter === $slug);
            ?>
              <div class="legend-item">
                <a href="?month=<?= $month ?>&year=<?= $year ?>&status=<?= urlencode($targetStatus) ?>"
                   class="legend-chip"
                   data-status="<?= $slug ?>"
                   title="Filter calendar by <?= htmlspecialchars($label) ?>"
                   style="background:<?= $cfg['bg'] ?>;color:<?= $cfg['color'] ?>;text-decoration:none;cursor:pointer;<?= $isActiveFilter ? 'outline:2px solid ' . $cfg['color'] . ';outline-offset:1px;' : '' ?>">
                  <div class="legend-dot" style="background:<?= $cfg['color'] ?>"></div>
                  <?= $label ?>
                </a>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Right Sidebar -->
        <div class="cal-sidebar">

          <!-- Upcoming Events -->
          <div class="card">
            <div class="card-header">
              <h2>📅 Upcoming Events</h2>
            </div>
            <div class="card-body" style="padding:4px 16px 12px;">
              <?php if (empty($upcomingList)): ?>
                <p style="font-size:.78rem;color:var(--text-muted);text-align:center;padding:20px 0;">No upcoming events.</p>
                <?php else: foreach ($upcomingList as $ev):
                  $resolvedStatus = resolveCalendarStatus($ev['status'], $ev['event_date'], $ev['end_date'] ?? null);
                  $cfg            = $statusConfig[$resolvedStatus] ?? $statusConfig['approved'];
                ?>
                  <div class="upcoming-item" onclick="location.href='<?= BASE_URL ?>/faculty/proposal-view.php?id=<?= $ev['id'] ?>&from=calendar'">
                    <div class="upcoming-date-box">
                      <div class="month"><?= date('M', strtotime($ev['event_date'])) ?></div>
                      <div class="day"><?= date('j', strtotime($ev['event_date'])) ?></div>
                      <?php if (date('Y', strtotime($ev['event_date'])) !== date('Y')): ?>
                        <div style="font-size:0.58rem;font-weight:700;opacity:0.75;line-height:1;margin-top:1px;"><?= date('Y', strtotime($ev['event_date'])) ?></div>
                      <?php endif; ?>
                    </div>
                    <div class="upcoming-info">
                      <div class="upcoming-title"><?= htmlspecialchars($ev['title']) ?></div>
                      <div class="upcoming-meta"><?= htmlspecialchars($ev['venue'] ?? 'Venue TBD') ?></div>
                      <div style="margin-top:4px;">
                        <span class="status-chip" data-status="<?= $resolvedStatus ?>" style="background:<?= $cfg['bg'] ?>;color:<?= $cfg['color'] ?>;">
                          <?= $cfg['label'] ?>
                        </span>
                      </div>
                    </div>
                  </div>
              <?php endforeach;
              endif; ?>
            </div>
          </div>

        </div><!-- cal-sidebar -->
      </div><!-- cal-layout -->

    </div>
  </div>

  <!-- Unified Google Calendar Floating Popup Script -->
  <script src="<?= BASE_URL ?>/assets/js/gcal-popup.js?v=<?= time() ?>"></script>
  <script>
    const BASE_URL = '<?= BASE_URL ?>';

    function handleCalendarEventClick(el, e) {
      if (e) e.stopPropagation();
      const raw = el.getAttribute('data-event');
      if (!raw) return;
      try {
        const data = JSON.parse(raw);
        if (data.canDelete) {
          data.onDelete = function() {
            fetch(BASE_URL + '/api/proposal-delete.php', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ id: data.id })
            })
            .then(r => r.json())
            .then(res => {
              if (res.success) {
                window.location.reload();
              } else {
                alert(res.error || 'Failed to delete proposal.');
              }
            })
            .catch(() => alert('Network error deleting proposal.'));
          };
        }
        openGCalPopup(el, data);
      } catch (err) {
        console.error('Error opening event details:', err);
      }
    }
  </script>
</body>

</html>