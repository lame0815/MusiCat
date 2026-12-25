<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

auth_boot();
auth_ensure_schema();

$next  = auth_safe_next((string)($_POST['next'] ?? $_GET['next'] ?? ''));
$error = null;

if (auth_user() !== null) {
    header('Location: ' . $next);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!auth_check_csrf($_POST['csrf'] ?? null)) {
        $error = 'Your session has expired. Please try again.';
    } else {
        $error = auth_login((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
        if ($error === null) {
            header('Location: ' . $next);
            exit;
        }
    }
}

$noAccounts = !auth_has_users() && auth_config_admin_name() === null;
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
$jsVersion  = 0;
require __DIR__ . '/head.php';
?>
<body class="page-login">
<form class="login-box" method="post" autocomplete="on">
  <h1>MusiCat</h1>
  <?php if ($noAccounts): ?>
    <p class="login-error">There is no user yet. Set <code>ADMIN_PASSWORD</code> in config.php.</p>
  <?php endif; ?>
  <?php if ($error): ?><p class="login-error" role="alert"><?= h($error) ?></p><?php endif; ?>
  <label>Username
    <input type="text" name="username" autocomplete="username" required autofocus>
  </label>
  <label>Password
    <input type="password" name="password" autocomplete="current-password" required>
  </label>
  <input type="hidden" name="csrf" value="<?= h(auth_csrf()) ?>">
  <input type="hidden" name="next" value="<?= h($next) ?>">
  <button type="submit" class="primary">Sign in</button>
</form>
</body>
</html>