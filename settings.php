<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

auth_require('edit');

$stats = ['tracks' => null, 'missing' => null, 'tags' => null, 'children' => null, 'licenses' => null, 'productions' => null];
try {
    $pdo = db();
    $stats['tracks']   = (int)$pdo->query('SELECT COUNT(*) FROM tracks WHERE missing = 0')->fetchColumn();
    $stats['missing']  = (int)$pdo->query('SELECT COUNT(*) FROM tracks WHERE missing = 1')->fetchColumn();
    $stats['tags']     = (int)$pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn();
    $stats['children'] = (int)$pdo->query('SELECT COUNT(*) FROM tracks WHERE parentId IS NOT NULL')->fetchColumn();
    // Last on purpose: if these tables are missing, the other statistics are still set
    $stats['licenses']    = (int)$pdo->query('SELECT COUNT(*) FROM licenses')->fetchColumn();
    $stats['productions'] = (int)$pdo->query('SELECT COUNT(*) FROM productions')->fetchColumn();
} catch (Throwable $e) {
    // Statistics are optional; the page works without them.
}

// Menu categories in display order
$categories = [
    'library'     => 'Library',
    'productions' => 'Productions',
    'licensing'   => 'Licensing',
    'admin'       => 'Administration',
];

$allPages = [
    [
        'cat'   => 'library',
        'perm'  => 'tag',
        'href'  => 'tags.php',
        'title' => 'Manage tags',
        'text'  => 'Create, rename, merge and delete tags. Shows the number of tracks per tag.',
        'info'  => $stats['tags'] !== null ? $stats['tags'] . ' tags' : null,
    ],
    [
        'cat'   => 'library',
        'perm'  => 'scan',
        'href'  => 'scan_admin.php',
        'title' => 'Scan library',
        'text'  => 'Starts the scanner, detects moved files and adds new ones. Shows the log live.',
        'info'  => $stats['tracks'] !== null ? $stats['tracks'] . ' tracks' : null,
    ],
    [
        'cat'   => 'library',
        'perm'  => 'cleanup',
        'href'  => 'cleanup.php',
        'title' => 'Clean up missing entries',
        'text'  => 'Lists entries whose file no longer exists and permanently deletes the selected ones from the database.',
        'info'  => $stats['missing'] !== null ? $stats['missing'] . ' missing' : null,
    ],
    [
        'cat'   => 'productions',
        'perm'  => 'production_edit',
        'href'  => 'productions.php',
        'title' => 'Productions',
        'text'  => 'Document which tracks were used in a video or other medium, with optional start and end times. Warns about blocked or expired licenses.',
        'info'  => $stats['productions'] !== null ? $stats['productions'] . ' productions' : null,
    ],
    [
        'cat'   => 'licensing',
        'perm'  => 'license_details',
        'href'  => 'licenses.php',
        'title' => 'Licenses',
        'text'  => 'Manage licensors, licenses and links to license documents. Shows the license IDs used by the scanner.',
        'info'  => $stats['licenses'] !== null ? $stats['licenses'] . ' licenses' : null,
    ],
    [
        'cat'   => 'licensing',
        'perm'  => 'license_details',
        'href'  => 'license_report.php',
        'title' => 'License Report',
        'text'  => 'Overview about used licenses.',
        'info'  => null,
    ],
    [
        'cat'   => 'admin',
        'perm'  => 'users',
        'href'  => 'users.php',
        'title' => 'Edit users',
        'text'  => 'Manage users and reset passwords.',
        'info'  => null,
    ],
];

// Only entries the signed-in user may use, grouped by category
$grouped = [];
foreach ($allPages as $p) {
    if (auth_can($p['perm'])) {
        $grouped[$p['cat']][] = $p;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Settings</title>
<link rel="stylesheet" href="style.css?v=<?= (int)@filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>

<?php $siteTitle = 'Music Database'; require __DIR__ . '/header.php'; ?>

<h1>Settings</h1>
<p><a class="btn primary" href="index.php">← Back to list</a></p>

<?php foreach ($categories as $catKey => $catLabel): ?>
  <?php if (empty($grouped[$catKey])) { continue; } ?>
  <h2 class="settings-cat"><?= h($catLabel) ?></h2>
  <div class="settings-grid">
    <?php foreach ($grouped[$catKey] as $p): ?>
      <a class="settings-card" href="<?= h($p['href']) ?>">
        <h3><?= h($p['title']) ?></h3>
        <p><?= h($p['text']) ?></p>
        <?php if ($p['info'] !== null): ?><span class="settings-info"><?= h($p['info']) ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>

<div class="settings-note">
  <h2>Console tools</h2>
  <h5>scan.php</h5>
  <ul>
    <li><code>php scan.php [path] --license=ID [options]</code> – Reads the library and adds new tracks (alternatively use “Scan library”).</li>
    <li><code>path</code> or <code>--path=PATH</code> – Subfolder to scan, relative to the music folder or absolute inside it.</li>
    <li><code>--license=ID</code> – License assigned to new tracks (required).</li>
    <li><code>--typ=music|sfx|unknown</code> – Type for new tracks (default: music).</li>
    <li><code>--typ-existing</code> – Also sets the type on all tracks in the path.</li>
    <li><code>--retag</code> – Re-reads tags and ID3 fields of known files too. Only fills gaps, existing values are kept. Cannot be combined with <code>--quick</code>.</li>
    <li><code>--quick</code> – Only new or changed files, no move detection, no “missing” marking (defaults: <code>--limit=200</code>, <code>--max-seconds=120</code>).</li>
    <li><code>--limit=N</code> – Analyzes at most N files.</li>
    <li><code>--max-seconds=S</code> – Time budget in seconds.</li>
    <li><code>--dry-run</code> – Writes nothing, only reports.</li>
    <li><code>--no-thumbs</code> – Does not create covers and thumbnails.</li>
    <li><code>--help</code> – Shows the options.</li>
    </ul>
   <h5>group.php</h5>
    <ul>
    <li><code>php group.php groups.csv [--dry-run] [--force]</code> – Links main and child files via <code>parentId</code><?= $stats['children'] !== null ? ' (currently ' . (int)$stats['children'] . ' links)' : '' ?>.
      Each row of the CSV (separator <code>;</code>, header row skipped, UTF-8 or Windows-1252) holds the relative path of the main file and the child file.</li>
    <li><code>--dry-run</code> (group.php) – Shows what would change and discards all changes.</li>
    <li><code>--force</code> (group.php) – Overwrites a child file that already has a different parent.</li>
    <li><code>group.php</code> also sets <code>is_loopable</code> for file names containing “loop” and the BPM for names like “120 bpm” (20–400).</li>
  </ul>
</div>

</body>
</html>