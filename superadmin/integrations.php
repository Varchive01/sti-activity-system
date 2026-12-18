<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/superadmin-common.php';

[$user, $db, $bodyClass] = saInitPage();

$actionMsg = '';
$errorMsg  = '';

// Option A: Start interactive Outlook Mail OAuth reconnect using already-registered Microsoft callback URI
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['action'] ?? '') === 'connect_outlook_mail') {
    require_once __DIR__ . '/../includes/MicrosoftOAuthService.php';
    $msAuth = new MicrosoftOAuthService();
    $cfgChk = $msAuth->validateConfig();
    if (!empty($cfgChk['valid'])) {
        $mailState = $msAuth->generateState();
        $_SESSION['microsoft_mail_reauth'] = [
            'state'   => $mailState,
            'user_id' => (int)($user['id'] ?? 0),
        ];
        $authUrl = $msAuth->getAuthorizationUrl($mailState, [
            'scope'  => ['openid', 'profile', 'email', 'User.Read', 'https://graph.microsoft.com/Mail.Send', 'offline_access'],
            'prompt' => 'select_account',
        ]);
        header('Location: ' . $authUrl);
        exit;
    } else {
        $errorMsg = 'Microsoft OAuth configuration is incomplete: ' . ($cfgChk['error'] ?? 'Check OAUTH_CLIENT_ID/SECRET/TENANT_ID.');
    }
}

$mailReauthStatus = trim((string)($_GET['mail_reauth'] ?? ''));
if ($mailReauthStatus === 'ok') {
    $newSender = trim((string)($_GET['mail_sender'] ?? ''));
    $actionMsg = 'Outlook Mail OAuth reconnected successfully' . ($newSender !== '' ? " (active sender: {$newSender})" : '') . '.';
} elseif ($mailReauthStatus === 'denied') {
    $errorMsg = 'Outlook Mail authorization was cancelled or denied by Microsoft.';
} elseif ($mailReauthStatus === 'token_missing') {
    $errorMsg = 'Microsoft sign-in completed, but no Mail.Send refresh token was returned. Ensure offline_access consent is granted.';
} elseif ($mailReauthStatus === 'invalid_state' || $mailReauthStatus === 'missing_code') {
    $errorMsg = 'Outlook Mail reconnection session expired. Please click Reconnect Outlook Mail Account again.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAct = trim((string)($_POST['lookup_action'] ?? ''));
    if ($postAct === 'save_gemini_key') {
        $newKey = trim((string)($_POST['gemini_api_key'] ?? ''));
        saveSystemConfigValue($db, 'gemini_api_key', $newKey);
        logSystemAuditEvent('system_config', 'update_gemini_api_key', $newKey !== '' ? 'Updated Gemini API key via System Admin UI' : 'Cleared custom Gemini API key override', (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
        $actionMsg = $newKey !== '' ? "Gemini API key updated and active across all AI features." : "Custom Gemini API key cleared; using environment default.";
    } elseif ($postAct === 'save_mail_config') {
        $driverInput    = strtolower(trim((string)($_POST['mail_driver'] ?? 'auto')));
        $allowedDrivers = ['auto', 'brevo_api', 'graph', 'smtp'];
        if (!in_array($driverInput, $allowedDrivers, true)) {
            $driverInput = 'auto';
        }
        $brevoKeyInput  = trim((string)($_POST['brevo_api_key'] ?? ''));
        $brevoFromInput = trim((string)($_POST['brevo_from_email'] ?? ''));
        $fromNameInput  = trim((string)($_POST['mail_from_name'] ?? ''));

        if ($brevoFromInput !== '' && !filter_var($brevoFromInput, FILTER_VALIDATE_EMAIL)) {
            $errorMsg = 'Please enter a valid Brevo Verified Sender Email address.';
        } else {
            saveSystemConfigValue($db, 'mail_driver', $driverInput);
            if ($brevoKeyInput !== '') {
                saveSystemConfigValue($db, 'brevo_api_key', $brevoKeyInput);
            }
            saveSystemConfigValue($db, 'brevo_from_email', $brevoFromInput);
            if ($fromNameInput !== '') {
                saveSystemConfigValue($db, 'mail_from_name', $fromNameInput);
            }
            logSystemAuditEvent('system_config', 'update_mail_config', "Updated mail delivery config (driver={$driverInput}, brevo_sender=" . ($brevoFromInput ?: 'default') . ')', (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
            $actionMsg = 'Mail delivery configuration saved and active immediately.';
        }
    } elseif ($postAct === 'send_test_email') {
        $testEmail = trim((string)($_POST['test_email'] ?? ''));
        if (filter_var($testEmail, FILTER_VALIDATE_EMAIL)) {
            require_once __DIR__ . '/../includes/EmailService.php';
            $emailService = new EmailService();
            $sent = $emailService->sendNotification(
                $testEmail,
                $user['name'] ?? 'System Administrator',
                'STI-ARMES - System Mail Test',
                'System Integration Verification',
                'Testing',
                'This is a test notification sent from the System Administrator Cloud & AI Integrations page.',
                BASE_URL,
                null,
                'test_email'
            );
            if ($sent) {
                logSystemAuditEvent('system_config', 'send_test_email', "Sent test email to {$testEmail}", (int)$user['id'], $user['name'] ?? 'System Administrator', 'superadmin');
                $actionMsg = "Test email sent successfully to {$testEmail}. Please check your inbox (or spam folder).";
            } else {
                $errorMsg = "Failed to send test email to {$testEmail}. Check SMTP/Brevo credentials and PHP error logs.";
            }
        } else {
            $errorMsg = "Please enter a valid recipient email address.";
        }
    }
}

$health = saGetCloudHealth(true);
$gConnected      = $health['google']['connected'];
$gStatusNote     = $health['google']['note'];
$odStatus        = $health['onedrive']['status'];
$odBadge         = $health['onedrive']['badge'];
$odNote          = $health['onedrive']['note'];
$odAuthUrl       = $health['onedrive']['auth_url'];
$geminiActive    = $health['gemini']['active'];
$maskedGeminiKey = $health['gemini']['masked'];
$emailActive     = $health['email']['active'];
$emailBadge      = $health['email']['badge'] ?? ($emailActive ? '● Configured' : '⚠ Check Config');
$emailNote       = $health['email']['note'];
$emailDetails    = $health['email']['details'] ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include __DIR__ . '/../includes/head-theme-init.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Cloud &amp; AI Integrations – System Administrator</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/main.css?v=<?= time() ?>">
  <?= saSharedStyles() ?>
</head>
<body class="<?= htmlspecialchars($bodyClass) ?>">
  <?php include __DIR__ . '/../includes/sidebar.php'; ?>
  <div class="main-wrap">
    <header class="topbar">
      <div class="page-title">Cloud &amp; AI Integrations</div>
      <div class="topbar-right" style="display:flex; align-items:center; gap:10px;">
        <?php include __DIR__ . '/../includes/notification-topbar-widget.php'; ?>
        <?php include __DIR__ . '/../includes/topbar-profile.php'; ?>
      </div>
    </header>

    <div class="content">
      <?php if ($actionMsg): ?>
        <div class="alert alert-success" style="margin-bottom:16px;">✓ <?= htmlspecialchars($actionMsg) ?></div>
      <?php endif; ?>
      <?php if ($errorMsg): ?>
        <div class="alert alert-danger" style="margin-bottom:16px;">⚠ <?= htmlspecialchars($errorMsg) ?></div>
      <?php endif; ?>

      <div class="card">
        <div class="card-header">
          <div>
            <h2 style="margin:0;">🔗 Cloud &amp; AI Service Health &amp; Credentials</h2>
            <span style="font-size:0.78rem; color:var(--text-muted);">Live connection status, OAuth reauthorization, and Gemini API key management.</span>
          </div>
        </div>
        <div class="card-body">
          <div class="sa-grid-3">
            <!-- Google Forms -->
            <div style="border:1px solid var(--border); border-radius:10px; padding:16px; display:flex; flex-direction:column; justify-content:space-between; gap:12px;">
              <div>
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:8px;">
                  <strong>📋 Google Forms OAuth</strong>
                  <span class="badge <?= $gConnected ? 'badge-success' : 'badge-warning' ?>" style="font-size:0.72rem;"><?= $gConnected ? '● Connected' : '⚠ Needs Reauth' ?></span>
                </div>
                <div class="sa-integration-note"><?= htmlspecialchars($gStatusNote) ?></div>
              </div>
              <div>
                <a href="<?= BASE_URL ?>/api/google-oauth-callback.php?origin=<?= urlencode(BASE_URL) ?>&return_to=superadmin/integrations.php" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm sa-integration-btn">
                  ⚡ Reauthorize Google Connection ↗
                </a>
              </div>
            </div>

            <!-- OneDrive Storage -->
            <div style="border:1px solid var(--border); border-radius:10px; padding:16px; display:flex; flex-direction:column; justify-content:space-between; gap:12px;">
              <div>
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:8px;">
                  <strong>☁️ OneDrive Cloud Storage</strong>
                  <span class="badge <?= $odStatus === 'success' ? 'badge-success' : 'badge-warning' ?>" style="font-size:0.72rem;"><?= htmlspecialchars($odBadge) ?></span>
                </div>
                <div class="sa-integration-note"><?= htmlspecialchars($odNote) ?></div>
              </div>
              <div>
                <?php if ($odAuthUrl !== ''): ?>
                  <a href="<?= htmlspecialchars($odAuthUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-sm sa-integration-btn">
                    🔄 Reconnect OneDrive / Update Microsoft OAuth ↗
                  </a>
                <?php else: ?>
                  <button type="button" class="btn btn-outline btn-sm sa-integration-btn" onclick="alert('Configure OneDrive Client ID, Client Secret, and Tenant ID in config/onedrive_config.php first to enable interactive Microsoft OAuth.');">
                    🔄 Reconnect OneDrive / Update Microsoft OAuth
                  </button>
                <?php endif; ?>
              </div>
            </div>

            <!-- Gemini AI -->
            <div style="border:1px solid var(--border); border-radius:10px; padding:16px; display:flex; flex-direction:column; justify-content:space-between; gap:12px;">
              <div>
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:8px;">
                  <strong>✨ Gemini AI Service</strong>
                  <span class="badge <?= $geminiActive ? 'badge-success' : 'badge-warning' ?>" style="font-size:0.72rem;"><?= $geminiActive ? '● Active' : '⚠ Fallback Mode' ?></span>
                </div>
                <div class="sa-integration-note">
                  <?= $geminiActive ? 'Active Key: <code>' . htmlspecialchars($maskedGeminiKey) . '</code>' : 'No GEMINI_API_KEY configured; deterministic rule-based AI fallback is active.' ?>
                </div>
              </div>
              <form method="POST" style="display:flex; flex-direction:column; gap:8px;">
                <input type="hidden" name="lookup_action" value="save_gemini_key">
                <input type="password" name="gemini_api_key" class="form-control" style="font-size:0.8rem;" placeholder="New Gemini API key (blank = keep)">
                <button type="submit" class="btn btn-primary btn-sm sa-integration-btn">🔑 Update Gemini API Key</button>
              </form>
            </div>

            <!-- Email / Mail Delivery Service (Outlook Graph + Brevo HTTPS API + SMTP) -->
            <div style="border:1px solid var(--border); border-radius:10px; padding:16px; display:flex; flex-direction:column; justify-content:space-between; gap:12px;">
              <div>
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:8px;">
                  <strong>📧 Email Delivery Service</strong>
                  <span class="badge <?= $emailActive ? 'badge-success' : 'badge-warning' ?>" style="font-size:0.72rem;"><?= htmlspecialchars($emailBadge) ?></span>
                </div>
                <div class="sa-integration-note" style="margin-bottom:10px;"><?= htmlspecialchars($emailNote) ?></div>

                <a href="?action=connect_outlook_mail" class="btn btn-outline btn-sm sa-integration-btn" style="margin-bottom:10px;">
                  🔄 Reconnect Outlook Mail Account ↗
                </a>

                <form method="POST" style="display:flex; flex-direction:column; gap:7px; padding-top:8px; border-top:1px dashed var(--border);">
                  <input type="hidden" name="lookup_action" value="save_mail_config">
                  <select name="mail_driver" class="form-control" style="font-size:0.78rem; height:34px;">
                    <?php $curDriver = $emailDetails['driver'] ?? 'auto'; ?>
                    <option value="auto" <?= $curDriver === 'auto' ? 'selected' : '' ?>>Auto (Brevo HTTPS API → Outlook → SMTP)</option>
                    <option value="brevo_api" <?= $curDriver === 'brevo_api' ? 'selected' : '' ?>>Brevo HTTPS API (Port 443 — Live Host Safe)</option>
                    <option value="graph" <?= $curDriver === 'graph' ? 'selected' : '' ?>>Outlook / Microsoft Graph API</option>
                    <option value="smtp" <?= $curDriver === 'smtp' ? 'selected' : '' ?>>Brevo SMTP (Port 587)</option>
                  </select>
                  <input type="password" name="brevo_api_key" class="form-control" style="font-size:0.78rem;" placeholder="<?= !empty($emailDetails['brevo_api_set']) ? 'Brevo API Key (' . htmlspecialchars($emailDetails['masked_brevo']) . ' — blank = keep)' : 'Brevo v3 API Key (xkeysib-...)' ?>">
                  <input type="email" name="brevo_from_email" class="form-control" style="font-size:0.78rem;" placeholder="Verified Brevo Sender Email (non-Outlook)" value="<?= htmlspecialchars($emailDetails['brevo_from'] ?? '') ?>">
                  <input type="text" name="mail_from_name" class="form-control" style="font-size:0.78rem;" placeholder="Sender Display Name" value="<?= htmlspecialchars($emailDetails['from_name'] ?? 'STI Activity System') ?>">
                  <button type="submit" class="btn btn-outline btn-sm sa-integration-btn">💾 Save Mail Settings</button>
                </form>
              </div>
              <form method="POST" style="display:flex; flex-direction:column; gap:8px; padding-top:8px; border-top:1px dashed var(--border);">
                <input type="hidden" name="lookup_action" value="send_test_email">
                <input type="email" name="test_email" class="form-control" style="font-size:0.8rem;" placeholder="Recipient email for test" value="<?= htmlspecialchars($user['email'] ?? '') ?>" required>
                <button type="submit" class="btn btn-primary btn-sm sa-integration-btn">📨 Send Test Email</button>
              </form>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <?php include __DIR__ . '/../includes/superadmin-help-modal.php'; ?>
</body>
</html>
