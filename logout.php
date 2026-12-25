<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

auth_boot();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && auth_check_csrf($_POST['csrf'] ?? null)) {
    auth_logout();
}
header('Location: login.php');
exit;
