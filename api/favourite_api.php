<?php
declare(strict_types=1);

require __DIR__ . '/../config.php';
require __DIR__ . '/../auth.php';

header('Content-Type: application/json; charset=utf-8');

function fav_fail(int $code, string $msg): never
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fav_fail(405, 'POST required.');
}
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) {
    fav_fail(400, 'Invalid request.');
}
if (!hash_equals(auth_csrf(), (string)($in['csrf'] ?? ''))) {
    fav_fail(403, 'Invalid security token. Please reload the page.');
}
if (!auth_can('edit')) {
    fav_fail(403, 'Not allowed.');
}

$id  = (int)($in['id'] ?? 0);
$pdo = db();
$pdo->prepare('UPDATE tracks SET favorite = IF(favorite = 1, 0, 1) WHERE id = ?')->execute([$id]);
$st = $pdo->prepare('SELECT favorite FROM tracks WHERE id = ?');
$st->execute([$id]);
$v = $st->fetchColumn();
if ($v === false) {
    fav_fail(404, 'Entry not found.');
}
echo json_encode(['favorite' => (int)$v === 1]);
