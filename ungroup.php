<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';



header('Content-Type: application/json; charset=utf-8');

auth_require_api('edit');

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['error' => 'Nur POST erlaubt.'], 405);
}

$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    json_out(['error' => 'Ungültige Anfrage.'], 400);
}

$sessionToken = (string)($_SESSION['api_csrf'] ?? '');
$postToken    = (string)($input['csrf'] ?? '');
if ($sessionToken === '' || !hash_equals($sessionToken, $postToken)) {
    json_out(['error' => 'Ungültiges CSRF-Token.'], 403);
}

$id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
if ($id === false || $id === null || $id <= 0) {
    json_out(['error' => 'Ungültige Titel-ID.'], 400);
}

$pdo = null;
try {
    $pdo = db();
    $pdo->beginTransaction();

    $st = $pdo->prepare('SELECT id FROM tracks WHERE id = :id');
    $st->execute([':id' => $id]);
    if (!$st->fetchColumn()) {
        $pdo->rollBack();
        json_out(['error' => 'Titel nicht gefunden.'], 404);
    }

    $st = $pdo->prepare('SELECT COUNT(*) FROM tracks WHERE parentId = :id');
    $st->execute([':id' => $id]);
    if ((int)$st->fetchColumn() === 0) {
        $pdo->rollBack();
        json_out(['error' => 'Dieser Titel hat keine untergeordneten Titel.'], 409);
    }

    $st = $pdo->prepare('UPDATE tracks SET parentId = NULL WHERE parentId = :id');
    $st->execute([':id' => $id]);
    $affected = $st->rowCount();

    $pdo->commit();
    json_out(['ok' => true, 'ungrouped' => $affected]);
} catch (Throwable $e) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('ungroup.php: ' . $e->getMessage());
    json_out(['error' => 'Datenbankfehler.'], 500);
}