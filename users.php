<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/users_api.php';

$me = auth_require('users');
auth_ensure_schema();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $_SESSION['flash'] = users_handle_post($me);
    header('Location: users.php');
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$users      = auth_user_list();
$cfgAdmin   = auth_config_admin_name();
$csrf       = auth_csrf();
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
$jsVersion  = (int)@filemtime(__DIR__ . '/users.js');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Users – Music Database</title>
<link rel="stylesheet" href="style.css?v=<?= $cssVersion ?>">
</head>
<body class="page-admin">
<?php $siteTitle = 'Music Database'; require __DIR__ . '/header.php'; ?>

<h1>User administration</h1>
<p><a class="btn primary" href="settings.php">← Settings</a></p>

<?php if ($flash): ?>
  <p class="flash <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="alert"><?= h((string)$flash[1]) ?></p>
<?php endif; ?>

<div class="wrap">
  <table class="users-table">
    <thead>
      <tr>
        <th>User</th><th>Email</th><th>Role</th><th>Active</th><th>Last login</th><th>Actions</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($users as $u):
        $uid   = (int)$u['id'];
        $isMe  = ($uid === (int)$me['id']);
        $isCfg = ($cfgAdmin !== null && $u['username'] === $cfgAdmin);
        $f     = 'f' . $uid;
    ?>
      <tr>
        <td>
          <strong><?= h($u['username']) ?></strong>
          <?php if ($isMe): ?><span class="muted"> (you)</span><?php endif; ?>
          <?php if ($isCfg): ?><div class="muted">Account from config.php</div><?php endif; ?>
        </td>
        <td><input type="email" name="email" form="<?= $f ?>" value="<?= h($u['email']) ?>" required></td>
        <td>
          <select name="role" form="<?= $f ?>" <?= $isCfg ? 'disabled' : '' ?>>
            <?php foreach (AUTH_ROLE_LABELS as $key => $label): ?>
              <option value="<?= h($key) ?>" <?= $u['role'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($isCfg): ?><input type="hidden" name="role" value="admin" form="<?= $f ?>"><?php endif; ?>
        </td>
        <td class="center">
          <input type="checkbox" name="active" value="1" form="<?= $f ?>"
                 <?= (int)$u['active'] === 1 ? 'checked' : '' ?> <?= ($isCfg || $isMe) ? 'disabled' : '' ?>>
          <?php if ($isCfg || $isMe): ?><input type="hidden" name="active" value="1" form="<?= $f ?>"><?php endif; ?>
        </td>
        <td class="muted"><?= h($u['last_login'] ?? '–') ?></td>
        <td class="user-actions">
          <form id="<?= $f ?>" method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="<?= $uid ?>">
            <button type="submit">Save</button>
          </form>
          <?php if (!$isCfg): ?>
            <form method="post" class="pw-form">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="setpw">
              <input type="hidden" name="id" value="<?= $uid ?>">
              <input type="password" name="password" placeholder="New password" autocomplete="new-password" required>
              <button type="submit">Set password</button>
            </form>
          <?php endif; ?>
          <?php if (!$isCfg && !$isMe): ?>
            <form method="post" class="js-confirm" data-confirm="<?= h('Really delete user ' . $u['username'] . '?') ?>">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= $uid ?>">
              <button type="submit" class="danger">Delete</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<h3 class="section-title">Create new user</h3>
<form class="panel create-form" method="post">
  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
  <input type="hidden" name="action" value="create">
  <label>Username <input type="text" name="username" required pattern="[A-Za-z0-9._\-]{3,64}"></label>
  <label>Email <input type="email" name="email" required></label>
  <label>Password (min. <?= AUTH_MIN_PASSWORD ?> characters)
    <input type="password" name="password" autocomplete="new-password" required minlength="<?= AUTH_MIN_PASSWORD ?>">
  </label>
  <label>Role
    <select name="role">
      <?php foreach (AUTH_ROLE_LABELS as $key => $label): ?>
        <option value="<?= h($key) ?>"><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <button type="submit" class="primary">Create</button>
</form>

<p class="muted">Roles: User = listen, rate, download · Editor = additionally edit and assign · Administrator = additionally scan and manage users.</p>

<script src="./users.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>
