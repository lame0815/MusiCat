<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

auth_require('scan');

if (!function_exists('h')) {
    function h(?string $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

$topDirs = [];
foreach (@scandir(MUSIC_ROOT) ?: [] as $d) {
    if ($d !== '.' && $d !== '..' && is_dir(MUSIC_ROOT . '/' . $d)) {
        $topDirs[] = $d;
    }
}
sort($topDirs, SORT_NATURAL | SORT_FLAG_CASE);

$licenseList = db()->query(
    'SELECT l.id, l.label, l.validity_status, o.name AS licensor
     FROM licenses l JOIN licensors o ON o.id = l.licensor_id
     ORDER BY l.id DESC'
)->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Scan</title>
<link rel="stylesheet" href="style.css">
<script src="scan_admin.js" defer></script>
</head>
<body>
<?php $siteTitle = 'Music Database'; require __DIR__ . '/header.php'; ?>
<h1>Scan music folder</h1>
 <a class="btn primary" href="settings.php">← Settings</a>

<form id="scan-form" autocomplete="off">
  <label>Path (relative to the music folder, <code>.</code> for everything)
    <input type="text" id="path" list="dirs" required>
    <datalist id="dirs">
      <?php foreach ($topDirs as $d): ?>
        <option value="<?= h($d) ?>">
      <?php endforeach; ?>
    </datalist>
  </label>

  <label>Type
    <select id="typ" required>
      <option value="">Please select</option>
      <option value="music">music</option>
      <option value="sfx">sfx</option>
      <option value="unknown">unknown</option>
    </select>
  </label>

  <label>License for new tracks
    <select id="license" required>
      <option value="">Please select</option>
      <?php foreach ($licenseList as $l): ?>
        <?php
          $warn = in_array($l['validity_status'], LICENSE_WARN_STATUSES, true)
              ? ' [' . (LICENSE_VALIDITY[$l['validity_status']] ?? $l['validity_status']) . ']'
              : '';
        ?>
        <option value="<?= (int)$l['id'] ?>">#<?= (int)$l['id'] ?> – <?= h($l['label']) ?> (<?= h($l['licensor']) ?>)<?= h($warn) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php if (!$licenseList): ?>
    <p>No licenses yet. <a href="licenses.php?license=new">Create a license first.</a></p>
  <?php endif; ?>

  <fieldset>
    <legend>Options</legend>
    <label class="check"><input type="checkbox" id="dry_run"> Dry run (write nothing)</label>
    <label class="check"><input type="checkbox" id="quick"> Quick run (new and changed files only)</label>
    <label class="check"><input type="checkbox" id="retag"> Re-read tags and thumbnails for existing tracks</label>
    <label class="check"><input type="checkbox" id="typ_existing"> Also set the type for existing tracks in this path</label>
    <label class="check"><input type="checkbox" id="no_thumbs"> Do not create thumbnails</label>
  </fieldset>

  <div class="row">
    <button type="submit" id="start" disabled>Start scan</button>
    <button type="button" id="stop" disabled>Stop</button>
  </div>
  <div id="msg" role="alert"></div>
</form>

<div id="state">Status: </div>
<progress id="bar" value="0" max="1" hidden></progress>
<table id="stats"></table>
<pre id="log" hidden></pre>
</body>
</html>