<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/account_api.php';

$me = auth_require('view');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $_SESSION['flash'] = account_handle_post($me);
    header('Location: account.php');
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$row        = auth_user_get((int)$me['id']);
$isCfgAdmin = ($row['username'] === auth_config_admin_name());
$csrf       = auth_csrf();
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Account – Music Database</title>
<link rel="stylesheet" href="style.css?v=<?= $cssVersion ?>">
</head>
<body class="page-admin">
<?php $siteTitle = 'Music Database'; require __DIR__ . '/header.php'; ?>

<h1>My account</h1>
<p><a class="btn primary" href="index.php">← To list</a></p>

<?php if ($flash): ?>
  <p class="flash <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="alert"><?= h((string)$flash[1]) ?></p>
<?php endif; ?>

<div class="panel">
  <dl class="details">
    <div><dt>Username</dt><dd><?= h($row['username']) ?></dd></div>
    <div><dt>Role</dt><dd><?= h(AUTH_ROLE_LABELS[$row['role']] ?? $row['role']) ?></dd></div>
    <div><dt>Last login</dt><dd><?= h($row['last_login'] ?? '–') ?></dd></div>
  </dl>
</div>

<form class="panel form-col" method="post">
  <h3>Change email address</h3>
  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
  <input type="hidden" name="action" value="email">
  <label>Email <input type="email" name="email" value="<?= h($row['email']) ?>" required></label>
  <label>Current password <input type="password" name="current" autocomplete="current-password" required></label>
  <button type="submit" class="primary">Save</button>
</form>

<form class="panel form-col" method="post">
  <h3>Change password</h3>
  <?php if ($isCfgAdmin): ?>
    <p class="muted">The password of this account is set via <code>ADMIN_PASSWORD</code> in config.php.</p>
  <?php else: ?>
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="password">
    <label>Current password <input type="password" name="current" autocomplete="current-password" required></label>
    <label>New password (min. <?= AUTH_MIN_PASSWORD ?> characters)
      <input type="password" name="new" autocomplete="new-password" required minlength="<?= AUTH_MIN_PASSWORD ?>">
    </label>
    <label>Repeat new password <input type="password" name="confirm" autocomplete="new-password" required></label>
    <button type="submit" class="primary">Change password</button>
  <?php endif; ?>
</form>
</body>
</html>