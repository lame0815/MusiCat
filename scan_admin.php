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

$licenseList = db()->query(
    'SELECT l.id, l.label, l.validity_status, o.name AS licensor
     FROM licenses l JOIN licensors o ON o.id = l.licensor_id
     ORDER BY l.id DESC'
)->fetchAll();

$options = [
    ['path or --path=PATH', 'Subfolder to scan, relative to the music folder (or absolute inside it). Without it, the whole library is scanned.'],
    ['--license=ID', 'License assigned to new tracks. Required.'],
    ['--typ=music|sfx|unknown', 'Type for new tracks. Default: music.'],
    ['--typ-existing', 'Also sets the type on all existing tracks in the path.'],
    ['--retag', 'Re-reads tags and ID3 fields of known files. Only fills gaps, existing values are kept. Cannot be combined with --quick.'],
    ['--quick', 'Only new or changed files, no move detection, no "missing" marking. Defaults: --limit=200, --max-seconds=120.'],
    ['--limit=N', 'Analyze at most N files.'],
    ['--max-seconds=S', 'Time budget in seconds.'],
    ['--dry-run', 'Write nothing, only report.'],
    ['--no-thumbs', 'Do not create covers and thumbnails.'],
    ['--help', 'Show the options.'],
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Scan – Music Database</title>
<link rel="stylesheet" href="style.css">
</head>
<body class="page-admin">
<?php $siteTitle = 'Music Database'; require __DIR__ . '/header.php'; ?>
<h1>Scan the music folder</h1>
<p><a class="btn primary" href="settings.php">← Settings</a></p>

<p>Scanning is done on the command line with <code>scan.php</code>. It has no time limit, can handle very large collections and does not depend on a browser session.</p>

<div class="panel">
  <h3>1. Create the license</h3>
  <p>Every new track receives the license you pass to the scanner, so the license must exist <strong>before</strong> the scan. Existing tracks keep their license.</p>
  <?php if (!$licenseList): ?>
    <p>No licenses yet. <a href="licenses.php?license=new">Create a license first.</a></p>
  <?php else: ?>
    <table>
      <thead><tr><th>ID</th><th>Label</th><th>Licensor</th><th>Validity</th></tr></thead>
      <tbody>
      <?php foreach ($licenseList as $l): ?>
        <tr>
          <td><code><?= (int)$l['id'] ?></code></td>
          <td><?= h($l['label']) ?></td>
          <td><?= h($l['licensor']) ?></td>
          <td><?= h(LICENSE_VALIDITY[$l['validity_status']] ?? $l['validity_status']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p><a href="licenses.php?license=new">Create another license</a></p>
  <?php endif; ?>
</div>

<div class="panel">
  <h3>2. Open a terminal</h3>
  <p>Open a command line in the MusiCat folder (the folder that contains <code>scan.php</code>). The <code>php</code> command must be the PHP command line interface; if it is not in your PATH, use its full path instead.</p>
  <p>Your music folder is <code><?= h(MUSIC_ROOT) ?></code>. Paths are given relative to it.</p>
</div>

<div class="panel">
  <h3>3. Start the scan</h3>
  <pre>php scan.php [path] --license=ID [options]</pre>
  <p>Examples:</p>
  <pre># Test first: write nothing, only report
php scan.php "sfx/Impacts" --license=3 --typ=sfx --dry-run

# Real run
php scan.php "sfx/Impacts" --license=3 --typ=sfx

# Whole library, only new or changed files
php scan.php --license=3 --quick</pre>
  <p>Put paths with spaces in quotes. A path must not start with <code>/</code> unless it is the full system path inside the music folder.</p>
</div>

<div class="panel">
  <h3>Options</h3>
  <table>
    <thead><tr><th>Option</th><th>Description</th></tr></thead>
    <tbody>
    <?php foreach ($options as [$opt, $desc]): ?>
      <tr><td><code><?= h($opt) ?></code></td><td><?= h($desc) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<div class="panel">
  <h3>4. While and after the scan</h3>
  <ul>
    <li>Only one scan can run at a time. A second start is rejected with "Another scan is already running."</li>
    <li>For long scans on a server, run the command in a session that survives disconnects, for example <code>screen</code> or <code>tmux</code>, or with <code>nohup</code> on Linux.</li>
    <li>Press <code>Ctrl+C</code> to interrupt the scan. Run it again afterwards; add <code>--quick</code> to process only new or changed files.</li>
    <li>At the end, the scanner prints statistics, for example the number of new tracks, new tags and thumbnails.</li>
    <li>Exit codes: <code>0</code> success, <code>1</code> runtime error or scan already running, <code>2</code> invalid or missing options.</li>
  </ul>
</div>

<div class="panel">
  <h3>What the scanner reads</h3>
  <ul>
    <li>Technical data: duration, sample rate, bit depth and channels.</li>
    <li>ID3 data: title, composer, album, album artist, subtitle, publisher, encoded by, year, track number, BPM and key.</li>
    <li>Tags: style from the genre field, mood from mood fields or a mood list in the comment, for example <code>Mood: calm, epic</code>.</li>
    <li>Covers: the embedded image or a file named <code>cover</code>, <code>folder</code>, <code>front</code>, <code>albumart</code> or <code>album</code> in the same folder.</li>
    <li>AI flag: set when a comment contains a term from <code>AI_COMMENT_TERMS</code>.</li>
  </ul>
  <p>To link main files and their variants afterwards, use <code>php group.php groups.csv</code>.</p>
</div>
</body>
</html>