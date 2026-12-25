<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Nur über die Kommandozeile.\n");
}
require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/getid3/getid3.php';
require_once __DIR__ . '/scan/MetadataReader.php';

$arg = $argv[1] ?? '';
if ($arg === '') {
    exit("Aufruf: php scan_debug.php \"Pfad\\zur\\Datei.wav\"\n");
}
$isAbs = (bool)preg_match('~^([A-Za-z]:[\\\\/]|/)~', $arg);
$path = $isAbs ? $arg : rtrim(MUSIC_ROOT, '/\\') . DIRECTORY_SEPARATOR . $arg;
if (!is_file($path)) {
    exit("Datei nicht gefunden: $path\n");
}

$reader = new MetadataReader();
$info = $reader->raw($path);

echo "Top-Level-Schlüssel: " . implode(', ', array_keys($info)) . "\n";
echo "tags-Gruppen: " . implode(', ', array_keys($info['tags'] ?? [])) . "\n";
foreach (($info['tags'] ?? []) as $group => $fields) {
    echo "  tags.$group: " . implode(', ', array_keys((array)$fields)) . "\n";
}
echo "\nFundstellen mit mood/tmoo/stimmung/comment:\n";

function walk(mixed $node, string $path, int $depth = 0): void
{
    if ($depth > 6 || !is_array($node)) {
        return;
    }
    foreach ($node as $k => $v) {
        $p = $path . '.' . $k;
        $hit = is_string($k) && preg_match('/mood|tmoo|stimmung|^comm?ent?$/i', $k);
        $desc = (is_array($v) && isset($v['description']) && is_string($v['description']) && preg_match('/mood|stimmung/i', $v['description']));
        if ($hit || $desc) {
            echo "  $p = " . substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 300) . "\n";
        }
        walk($v, $p, $depth + 1);
    }
}
walk($info, 'info');

$m = $reader->analyze($path, (int)filesize($path));
unset($m['avstart'], $m['avend']);
echo "\nErgebnis des Scanners:\n" . json_encode($m, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
