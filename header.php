<?php
declare(strict_types=1);

/**
 * Gemeinsame Kopfzeile. Einbinden direkt nach <body>:
 *   <?php $siteTitle = 'Musikdatenbank'; require __DIR__ . '/header.php'; ?>
 * Optional: $accountUrl (Standard: account.php)
 */
$siteTitle  = "MusiCat";
$accountUrl = $accountUrl ?? 'account.php';
$esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$authUser = function_exists('auth_user') ? auth_user() : null;
?>
<header class="site-header">
   <a class="brand" href="index.php"><img src="banner.png" alt="MusiCat"></a>
  <div class="header-right">
    <?php if ($authUser): ?>
      <span class="who"><?= $esc((string)$authUser['username']) ?>
        <span class="muted">(<?= $esc(AUTH_ROLE_LABELS[$authUser['role']] ?? '') ?>)</span></span>
    <?php endif; ?>

    <?php if ($authUser && auth_can('settings')): ?>
      <a class="account-link" href="settings.php" title="Einstellungen" aria-label="Einstellungen">
        <svg viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="2"
             stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/>
          <circle cx="12" cy="12" r="3"/>
        </svg>
      </a>
    <?php endif; ?>

    <a class="account-link" href="<?= $esc($accountUrl) ?>" title="Konto" aria-label="Konto">
      <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2"
           stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="12" cy="8" r="4"/>
        <path d="M4 21c0-4.4 3.6-8 8-8s8 3.6 8 8"/>
      </svg>
    </a> 

    <?php if ($authUser): ?>
      <form class="logout-form" method="post" action="logout.php">
        <input type="hidden" name="csrf" value="<?= $esc(auth_csrf()) ?>">
        <button type="submit" class="icon-btn" title="Abmelden" aria-label="Abmelden">⏻</button>
      </form>
    <?php endif; ?>
  </div>
<link rel="icon" href="icon.png">
</header>
