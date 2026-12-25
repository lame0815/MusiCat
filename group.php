<?php
declare(strict_types=1);

const GROUP_USAGE = <<<TXT
Usage: php group.php file.csv [options]

  file.csv     Semicolon-separated list: main file; child file (relative to MUSIC_ROOT).
               The first row is a header and is skipped. UTF-8 or Windows-1252.
  --dry-run    Write nothing, only report
  --force      Overwrite a child file that already has a different parent
  --help       This help

TXT;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only: php group.php file.csv [--dry-run] [--force]\n");
}

require __DIR__ . '/config.php';

set_time_limit(0);

/* ---------- Arguments ---------- */
$positional = [];
$dryRun = false;
$force  = false;
foreach (array_slice($argv ?? [], 1) as $a) {
    if ($a === '--dry-run') {
        $dryRun = true;
    } elseif ($a === '--force') {
        $force = true;
    } elseif ($a === '--help' || $a === '-h') {
        echo GROUP_USAGE;
        exit(0);
    } elseif (str_starts_with($a, '-')) {
        fwrite(STDERR, "Unknown option: $a\n\n" . GROUP_USAGE);
        exit(1);
    } else {
        $positional[] = $a;
    }
}
if (!$positional) {
    fwrite(STDERR, GROUP_USAGE);
    exit(1);
}
$csvPath = $positional[0];
if (!is_file($csvPath) || !is_readable($csvPath)) {
    fwrite(STDERR, "CSV file not readable: $csvPath\n");
    exit(1);
}

/* ---------- Check schema ---------- */
$pdo = db();
foreach (['path_hash', 'rel_path', 'parentId', 'is_loopable', 'bpm'] as $col) {
    if (!$pdo->query('SHOW COLUMNS FROM tracks LIKE ' . $pdo->quote($col))->fetch()) {
        fwrite(STDERR, "Column tracks.$col is missing. Please run php scan.php first or check the schema.\n");
        exit(1);
    }
}

/* ---------- Read CSV (UTF-8 or Windows-1252) ---------- */
$raw = (string)file_get_contents($csvPath);
if (str_starts_with($raw, "\xEF\xBB\xBF")) {
    $raw = substr($raw, 3);
}
if (!mb_check_encoding($raw, 'UTF-8')) {
    $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
}
$fh = fopen('php://temp', 'r+');
fwrite($fh, $raw);
rewind($fh);

/* ---------- Helpers ---------- */
function normalizePath(string $p): string {
    $p = str_replace('\\', '/', trim($p));
    $p = preg_replace('~/{2,}~', '/', $p) ?? $p;
    while (str_starts_with($p, './')) {
        $p = substr($p, 2);
    }
    return ltrim($p, '/');
}

$selByHash = $pdo->prepare('SELECT id, parentId, rel_path, bpm, is_loopable FROM tracks WHERE path_hash = ?');
$selByPath = $pdo->prepare('SELECT id, parentId, rel_path, bpm, is_loopable FROM tracks WHERE rel_path = ? LIMIT 1');
$selParent = $pdo->prepare('SELECT parentId FROM tracks WHERE id = ?');
$setParent = $pdo->prepare('UPDATE tracks SET parentId = ? WHERE id = ?');
$setLoop   = $pdo->prepare('UPDATE tracks SET is_loopable = 1 WHERE id = ?');
$setBpm    = $pdo->prepare('UPDATE tracks SET bpm = ? WHERE id = ?');

$lookup = function (string $rel) use ($selByHash, $selByPath): ?array {
    $selByHash->execute([sha1($rel)]);
    $row = $selByHash->fetch();
    if ($row) {
        return $row;
    }
    $selByPath->execute([$rel]);
    return $selByPath->fetch() ?: null;
};

/** Prevents cycles: is $sub in the ancestor chain of $main? */
$wouldCycle = function (int $main, int $sub) use ($selParent): bool {
    $cur = $main;
    for ($i = 0; $i < 100 && $cur > 0; $i++) {
        if ($cur === $sub) {
            return true;
        }
        $selParent->execute([$cur]);
        $p = $selParent->fetchColumn();
        $cur = ($p === false || $p === null) ? 0 : (int)$p;
    }
    return false;
};

$stats = [
    'rows' => 0, 'assigned' => 0, 'already' => 0, 'main_missing' => 0, 'child_missing' => 0,
    'conflicts' => 0, 'overwritten' => 0, 'cycles' => 0, 'invalid' => 0,
    'loop_set' => 0, 'bpm_set' => 0, 'errors' => 0,
];
$handled = [];

/** Rules per file: "loop" in the file name sets is_loopable, "<2-3 digits>bpm" sets bpm. */
$applyFileRules = function (array $rec, string $rel) use (&$handled, &$stats, $setLoop, $setBpm): void {
    $id = (int)$rec['id'];
    if (isset($handled[$id])) {
        return;
    }
    $handled[$id] = true;

    $pos  = strrpos($rel, '/');
    $name = $pos === false ? $rel : substr($rel, $pos + 1);

    if (stripos($name, 'loop') !== false && (int)$rec['is_loopable'] !== 1) {
        $setLoop->execute([$id]);
        $stats['loop_set']++;
        echo "  Loop: #$id $name -> is_loopable = 1\n";
    }

    if (preg_match('/(?<!\d)(\d{2,3})\s*bpm/i', $name, $m)) {
        $bpm = (int)$m[1];
        if ($bpm >= GROUP_BPM_MIN && $bpm <= GROUP_BPM_MAX && ($rec['bpm'] === null || (int)$rec['bpm'] !== $bpm)) {
            $setBpm->execute([$bpm, $id]);
            $stats['bpm_set']++;
            $old = $rec['bpm'] === null ? 'empty' : (string)$rec['bpm'];
            echo "  BPM: #$id $name -> bpm = $bpm (before: $old)\n";
        }
    }
};

/* ---------- Processing ---------- */
if ($dryRun) {
    echo "DRY RUN: changes are discarded at the end.\n";
}
$pdo->beginTransaction();

$lineNo = 0;
$header = true;
while (($cols = fgetcsv($fh, 0, ';', '"', '\\')) !== false) {
    $lineNo++;
    if ($header) {
        $header = false;
        continue;
    }
    if ($cols === [null] || count($cols) === 0) {
        continue;
    }
    $stats['rows']++;

    $mainRel = normalizePath((string)($cols[0] ?? ''));
    $subRel  = normalizePath((string)($cols[1] ?? ''));
    if ($mainRel === '' || $subRel === '') {
        $stats['invalid']++;
        echo "Line $lineNo: incomplete, skipped.\n";
        continue;
    }

    try {
        $main = $lookup($mainRel);
        $sub  = $lookup($subRel);

        if (!$main) {
            $stats['main_missing']++;
            echo "Line $lineNo: main file not found: $mainRel\n";
        }
        if (!$sub) {
            $stats['child_missing']++;
            echo "Line $lineNo: child file not found: $subRel\n";
        }
        if (!$main || !$sub) {
            continue;
        }

        $mainId = (int)$main['id'];
        $subId  = (int)$sub['id'];

        if ($mainId === $subId) {
            $stats['invalid']++;
            echo "Line $lineNo: main and child file are identical, skipped.\n";
            continue;
        }
        if ($wouldCycle($mainId, $subId)) {
            $stats['cycles']++;
            echo "Line $lineNo: cycle (main file #$mainId is itself a descendant of #$subId), skipped.\n";
            continue;
        }

        $currentParent = $sub['parentId'] === null ? null : (int)$sub['parentId'];
        if ($currentParent === $mainId) {
            $stats['already']++;
        } elseif ($currentParent !== null && !$force) {
            $stats['conflicts']++;
            echo "Line $lineNo: #$subId already has parent #$currentParent (use --force to overwrite): $subRel\n";
            continue;
        } else {
            $setParent->execute([$mainId, $subId]);
            if ($currentParent !== null) {
                $stats['overwritten']++;
            }
            $stats['assigned']++;
            echo "Line $lineNo: #$subId -> parent #$mainId\n";
        }

        $applyFileRules($main, $mainRel);
        $applyFileRules($sub, $subRel);
    } catch (Throwable $e) {
        $stats['errors']++;
        fwrite(STDERR, "Line $lineNo: ERROR " . $e->getMessage() . "\n");
    }
}
fclose($fh);

if ($dryRun) {
    $pdo->rollBack();
} else {
    $pdo->commit();
}

echo "\n" . ($dryRun ? "Dry run finished (nothing saved).\n" : "Done.\n");
echo "Rows: {$stats['rows']}, newly assigned: {$stats['assigned']} (overwritten: {$stats['overwritten']}), "
   . "already correct: {$stats['already']}\n";
echo "Main file missing: {$stats['main_missing']}, child file missing: {$stats['child_missing']}, "
   . "conflicts: {$stats['conflicts']}, cycles: {$stats['cycles']}, invalid: {$stats['invalid']}, errors: {$stats['errors']}\n";
echo "Loop set: {$stats['loop_set']}, BPM set: {$stats['bpm_set']}\n";