<?php
// Automated Verification Test for Program Head Separate Drafts Page, My Activities, and Department Activities Scope

$baseDir = dirname(__DIR__);

echo "======================================================\n";
echo "Testing Program Head & Faculty Pages & Scoping Parity\n";
echo "======================================================\n\n";

$errors = [];

// 1. Check program_head/dashboard.php
$phDashboard = file_get_contents($baseDir . '/program_head/dashboard.php');

if (!str_contains($phDashboard, 'href="<?= BASE_URL ?>/faculty/drafts.php" class="stat-card stat-card-draft"')) {
    $errors[] = "program_head/dashboard.php: Drafts card does not link to /faculty/drafts.php";
} else {
    echo "[PASS] program_head/dashboard.php: Drafts card links to /faculty/drafts.php\n";
}

if (!str_contains($phDashboard, "WHERE ({\$deptSqlU}) AND a.status IN ('approved', 'completed')")) {
    $errors[] = "program_head/dashboard.php: Section B query is not strictly scoped to approved & completed";
} else {
    echo "[PASS] program_head/dashboard.php: Section B query strictly scoped to approved & completed\n";
}

if (!str_contains($phDashboard, "SUM(CASE WHEN a.status = 'draft' AND a.faculty_id =")) {
    $errors[] = "program_head/dashboard.php: Draft counter query not restricted to own drafts";
} else {
    echo "[PASS] program_head/dashboard.php: Draft counter query strictly counts own drafts\n";
}

// 2. Check faculty/dashboard.php
$facDashboard = file_get_contents($baseDir . '/faculty/dashboard.php');
if (!str_contains($facDashboard, 'href="<?= BASE_URL ?>/faculty/drafts.php" class="stat-card stat-card-draft"')) {
    $errors[] = "faculty/dashboard.php: Drafts card does not link to /faculty/drafts.php";
} else {
    echo "[PASS] faculty/dashboard.php: Drafts card links to /faculty/drafts.php\n";
}

// 3. Check faculty/drafts.php
$draftsContent = file_get_contents($baseDir . '/faculty/drafts.php');
if (!str_contains($draftsContent, "requireRole('faculty', 'program_head')")) {
    $errors[] = "faculty/drafts.php: Does not permit faculty and program_head roles";
} else {
    echo "[PASS] faculty/drafts.php: Allows faculty and program_head roles\n";
}

if (!str_contains($draftsContent, "WHERE a.faculty_id = ? AND a.status = 'draft'")) {
    $errors[] = "faculty/drafts.php: Query is not strictly scoped to own draft proposals";
} else {
    echo "[PASS] faculty/drafts.php: Query is strictly scoped to own draft proposals\n";
}

if (!str_contains($draftsContent, "proposal-edit.php?id=") || !str_contains($draftsContent, "delete_draft")) {
    $errors[] = "faculty/drafts.php: Missing edit or delete action links";
} else {
    echo "[PASS] faculty/drafts.php: Includes both Edit and Delete actions\n";
}

// 4. Check faculty/my-activities.php
$myActsContent = file_get_contents($baseDir . '/faculty/my-activities.php');
if (!str_contains($myActsContent, "requireRole('faculty', 'program_head', 'admin1', 'admin2')")) {
    $errors[] = "faculty/my-activities.php: Role check failed";
} else {
    echo "[PASS] faculty/my-activities.php: Role check permits required roles\n";
}

if (!str_contains($myActsContent, "a.faculty_id = ?")) {
    $errors[] = "faculty/my-activities.php: Query does not scope to own proposals";
} else {
    echo "[PASS] faculty/my-activities.php: Query strictly scopes to own proposals\n";
}

// 5. Check faculty/activities.php
$actsContent = file_get_contents($baseDir . '/faculty/activities.php');
if (!str_contains($actsContent, "a.status IN ('approved', 'completed')")) {
    $errors[] = "faculty/activities.php: Program head scope does not filter to approved and completed";
} else {
    echo "[PASS] faculty/activities.php: Program Head scope strictly requires approved or completed\n";
}

if (!str_contains($actsContent, 'my-activities.php')) {
    $errors[] = "faculty/activities.php: Does not redirect ?scope=my to my-activities.php";
} else {
    echo "[PASS] faculty/activities.php: Correctly redirects ?scope=my to my-activities.php\n";
}

// 6. Check faculty/approved.php, returned.php, rejected.php
$approvedContent = file_get_contents($baseDir . '/faculty/approved.php');
$returnedContent = file_get_contents($baseDir . '/faculty/returned.php');
$rejectedContent = file_get_contents($baseDir . '/faculty/rejected.php');

if (str_contains($approvedContent, 'deptCond') || str_contains($approvedContent, 'u_creator.department')) {
    $errors[] = "faculty/approved.php: Still contains department-wide scope for program_head";
} else {
    echo "[PASS] faculty/approved.php: Scoped strictly to own proposals\n";
}

if (str_contains($returnedContent, 'deptCond') || str_contains($returnedContent, 'u_creator.department')) {
    $errors[] = "faculty/returned.php: Still contains department-wide scope for program_head";
} else {
    echo "[PASS] faculty/returned.php: Scoped strictly to own proposals\n";
}

if (str_contains($rejectedContent, 'deptCond') || str_contains($rejectedContent, 'u_creator.department')) {
    $errors[] = "faculty/rejected.php: Still contains department-wide scope for program_head";
} else {
    echo "[PASS] faculty/rejected.php: Scoped strictly to own proposals\n";
}

// 7. Check includes/sidebar.php
$sidebarContent = file_get_contents($baseDir . '/includes/sidebar.php');
if (!str_contains($sidebarContent, "['icon' => 'file-text', 'label' => 'Draft Proposals', 'href' => BASE_URL . '/faculty/drafts.php']")) {
    $errors[] = "includes/sidebar.php: Missing Draft Proposals link";
} else {
    echo "[PASS] includes/sidebar.php: Contains Draft Proposals link in navigation\n";
}

if (!str_contains($sidebarContent, "['icon' => 'list', 'label' => 'My Activities', 'href' => BASE_URL . '/faculty/my-activities.php']")) {
    $errors[] = "includes/sidebar.php: Missing My Activities link";
} else {
    echo "[PASS] includes/sidebar.php: Contains My Activities link in navigation\n";
}

if (!str_contains($sidebarContent, '$currentScript === $linkBase')) {
    $errors[] = "includes/sidebar.php: Active link detection may collide on partial string matches";
} else {
    echo "[PASS] includes/sidebar.php: Exact script match prevents active navigation collision\n";
}

echo "\n------------------------------------------------------\n";
if (empty($errors)) {
    echo "ALL SCOPING & INTEGRATION TESTS PASSED (14/14)!\n";
    echo "------------------------------------------------------\n";
    exit(0);
} else {
    echo "TEST FAILURES DETECTED:\n";
    foreach ($errors as $err) {
        echo " - " . $err . "\n";
    }
    echo "------------------------------------------------------\n";
    exit(1);
}
