<?php
declare(strict_types=1);

/* License helpers. Requires config.php (constants, db()). */

/** Quoted, comma-separated list for SQL IN (...). Empty list matches nothing. */
function license_sql_list(array $values): string
{
    if (!$values) {
        return "''";
    }
    return implode(',', array_map(static fn($v): string => db()->quote((string)$v), $values));
}

/** Condition "track is hidden from the default list". Needs: LEFT JOIN licenses l ON l.id = t.license_id */
function license_sql_hidden(): string
{
    return '(t.blocked = 1 OR COALESCE(l.validity_status, \'\') IN (' . license_sql_list(LICENSE_HIDDEN_STATUSES) . '))';
}

/** Expression for the computed state: none / valid / expired. */
function license_sql_state(): string
{
    return "(CASE WHEN l.id IS NULL THEN 'none'
                  WHEN l.valid_until IS NOT NULL AND l.valid_until < CURDATE() THEN 'expired'
                  ELSE 'valid' END)";
}

/** Interprets a row that contains license_id, blocked, block_note and the lic_* columns. */
function license_info(array $r): array
{
    $licenseId = (int)($r['license_id'] ?? 0);
    $validity  = (string)($r['lic_validity'] ?? '');
    $trackBlk  = (int)($r['blocked'] ?? 0) === 1;

    $state = 'none';
    if ($licenseId > 0) {
        $until = (string)($r['lic_until'] ?? '');
        $state = ($until !== '' && $until < date('Y-m-d')) ? 'expired' : 'valid';
    }

    $message = '';
    if ($trackBlk) {
        $note    = trim((string)($r['block_note'] ?? ''));
        $message = $note !== '' ? $note : 'This title is blocked.';
    } elseif (in_array($validity, LICENSE_WARN_STATUSES, true)) {
        $note    = trim((string)($r['lic_note'] ?? ''));
        $message = $note !== '' ? $note : 'License status: ' . (LICENSE_VALIDITY[$validity] ?? $validity) . '.';
    }

    return [
        'id'          => $licenseId,
        'label'       => (string)($r['lic_label'] ?? ''),
        'state'       => $state,
        'validity'    => $validity,
        'hidden'      => $trackBlk || in_array($validity, LICENSE_HIDDEN_STATUSES, true),
        'no_download' => $trackBlk || in_array($validity, LICENSE_NO_DOWNLOAD, true),
        'warn'        => $message !== '',
        'message'     => $message,
    ];
}

/** License info for a single track (view.php, download.php). */
function license_track_info(PDO $pdo, int $trackId): array
{
    $st = $pdo->prepare(
        'SELECT t.license_id, t.blocked, t.block_note,
                l.label AS lic_label, l.validity_status AS lic_validity,
                l.validity_note AS lic_note, l.valid_until AS lic_until
         FROM tracks t LEFT JOIN licenses l ON l.id = t.license_id
         WHERE t.id = ?'
    );
    $st->execute([$trackId]);
    return license_info($st->fetch() ?: []);
}

/** Full license with licensor and links, or null. */
function license_load(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare(
        'SELECT l.*, o.name AS licensor_name, o.website, o.account_url
         FROM licenses l JOIN licensors o ON o.id = l.licensor_id WHERE l.id = ?'
    );
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, url, label, doc_type, note, last_checked_on
         FROM license_links WHERE license_id = ? ORDER BY doc_type, label'
    );
    $st->execute([$id]);
    $row['links'] = $st->fetchAll();
    return $row;
}

/** Only http(s) links, optionally restricted to LICENSE_LINK_HOSTS. */
function license_valid_link(string $url): bool
{
    if ($url === '' || strlen($url) > 2048) {
        return false;
    }
    $u = parse_url($url);
    if ($u === false || empty($u['host']) || !in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true)) {
        return false;
    }
    return !LICENSE_LINK_HOSTS || in_array(strtolower($u['host']), LICENSE_LINK_HOSTS, true);
}


/** Session-based CSRF token for the license forms. */
function license_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (empty($_SESSION['license_csrf'])) {
        $_SESSION['license_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['license_csrf'];
}

function license_csrf_check(string $token): bool
{
    return $token !== '' && hash_equals(license_csrf_token(), $token);
}