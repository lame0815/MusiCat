<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only: php scan.php --license=ID\n");
}

require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/getid3/getid3.php';
foreach (['ScanOptions', 'Hashing', 'MetadataReader', 'FileWalker', 'TrackStore', 'ThumbService', 'ScanControl', 'Scanner'] as $class) {
    require_once __DIR__ . '/scan/' . $class . '.php';
}

const LICENSE_USAGE = "  --license=ID  License ID for new tracks (required)\n";

// --license=ID is handled here, the remaining arguments go to ScanOptions
$licenseId = null;
$scanArgv  = [$argv[0] ?? 'scan.php'];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('~^--license=(\d+)$~', $arg, $m)) {
        $licenseId = (int)$m[1];
    } else {
        $scanArgv[] = $arg;
    }
}

try {
    $opt = ScanOptions::fromArgv($scanArgv);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n\n" . ScanOptions::usage() . LICENSE_USAGE);
    exit(2);
}
if ($opt->help) {
    echo ScanOptions::usage() . LICENSE_USAGE;
    exit(0);
}
if ($licenseId === null || $licenseId <= 0) {
    fwrite(STDERR, "Missing required option --license=ID\n\n" . ScanOptions::usage() . LICENSE_USAGE);
    exit(2);
}

set_time_limit(0);
ini_set('memory_limit', '1024M');

$lock = fopen(ScanControl::path('scan.lock'), 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another scan is already running.\n");
    exit(1);
}

$control = new ScanControl();
$control->begin($argv);
register_shutdown_function(function () use ($control): void {
    if ($control->state() === 'running') {
        $control->finish('error', [], 'Terminated unexpectedly.');
    }
});

$base = realpath(MUSIC_ROOT);
if ($base === false || !is_dir($base)) {
    $control->finish('error', [], 'Music folder not found.');
    fwrite(STDERR, 'Music folder not found: ' . MUSIC_ROOT . "\n");
    exit(1);
}
$base = rtrim(str_replace('\\', '/', $base), '/');

try {
    $pdo = db();

    $st = $pdo->prepare('SELECT COUNT(*) FROM licenses WHERE id = ?');
    $st->execute([$licenseId]);
    if ((int)$st->fetchColumn() === 0) {
        throw new RuntimeException("License #$licenseId does not exist.");
    }

    $store = new TrackStore($pdo, $opt->dryRun);
    $store->ensureSchema();
    $store->setLicenseId($licenseId);

    if ($store->hasColumn('tracks', 'game_id')) {
        fwrite(STDERR, "Note: tracks.game_id still exists. Please run the migration (remove game_id and games).\n");
    }

    $thumbs = $opt->thumbs ? new ThumbService($opt->dryRun) : null;

    $reader  = new MetadataReader('always', defined('AI_COMMENT_TERMS') ? AI_COMMENT_TERMS : []);
    $scanner = new Scanner($store, $reader, $opt, $base, $control, $thumbs);
    $stats = $scanner->run();
    $stats['new_tags'] = $store->tagsNew;
    if ($thumbs !== null) {
        $stats = array_merge($stats, $thumbs->stats);
    }
    $control->finish($scanner->wasAborted() ? 'stopped' : 'done', $stats);
} catch (Throwable $e) {
    $control->finish('error', [], $e->getMessage());
    fwrite(STDERR, 'Aborted: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "\n" . ($scanner->wasAborted() ? "Stopped.\n" : "Done.\n");
foreach ($stats as $k => $v) {
    echo "  $k: $v\n";
}