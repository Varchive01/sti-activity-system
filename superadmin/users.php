<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

requireRole('superadmin');

$themeClass  = 'theme-dean';
$currentRole = 'superadmin';
$pageTitle   = 'User Management – System Administrator';

require_once __DIR__ . '/../includes/user-management-view.php';
