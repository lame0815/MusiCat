<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/api/setup_api.php';

$status = setup_status();
if ($status === 'ok') {
    header('Location: index.php');
    exit;
}

$connOk   = $status !== 'no_connection';
$dbOk     = $status === 'no_schema';
$schemaOk = false;
$mark     = static fn(bool $ok): string => $ok ? '✓' : '✗';
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Setup – MusiCat</title>
<link rel="stylesheet" href="style.css?v=<?= $cssVersion ?>">
</head>
<body class="page-admin">
<h1>MusiCat setup</h1>
<p>MusiCat cannot use its database yet. Follow the steps below, then reload this page.</p>

<div class="panel">
  <h3>Status</h3>
  <ul>
    <li><?= $mark($connOk) ?> Database server connection</li>
    <li><?= $mark($dbOk) ?> Database exists</li>
    <li><?= $mark($schemaOk) ?> Schema loaded</li>
  </ul>
</div>

<div class="panel">
  <h3>1. Create a database user</h3>
  <p>Use a dedicated user with rights on the MusiCat database only, not <code>root</code>.</p>
  <pre>CREATE USER '&lt;user&gt;'@'%' IDENTIFIED BY '&lt;password&gt;';
CREATE DATABASE &lt;database&gt; CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON &lt;database&gt;.* TO '&lt;user&gt;'@'%';</pre>
</div>

<div class="panel">
  <h3>2. Configure the connection</h3>
  <p>Set these values in <code>db.php</code></p>
  <ul>
    <li><code>DB_HOST</code></li>
    <li><code>DB_NAME</code></li>
    <li><code>DB_USER</code></li>
    <li><code>DB_PASS</code></li>
  </ul>
</div>

<div class="panel">
  <h3>3. Load the schema</h3>
  <p>Import <code>database.sql</code> from the MusiCat folder into the database:</p>
  <pre>mysql -u &lt;user&gt; -p &lt;database&gt; &lt; database.sql</pre>
  <p>With Docker, mount the file into the database container as <code>/docker-entrypoint-initdb.d/database.sql</code>. It is imported automatically when the container is created for the first time.</p>
</div>

<div class="panel">
  <h3>4. Reload</h3>
  <p><a class="btn primary" href="setup.php">Check again</a></p>
</div>
</body>
</html>