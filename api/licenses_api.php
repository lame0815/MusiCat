<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../inc/license.php';

auth_require('license_manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !license_csrf_check((string)($_POST['csrf'] ?? ''))) {
    http_response_code(400);
    exit('Bad request');
}

function lic_back(string $query, string $type, string $msg): void
{
    header('Location: ../licenses.php?' . ($query !== '' ? $query . '&' : '') . $type . '=' . rawurlencode($msg));
    exit;
}

function lic_text(string $key, int $max, bool $required = false): ?string
{
    $v = trim((string)($_POST[$key] ?? ''));
    if ($v === '') {
        if ($required) {
            throw new InvalidArgumentException("Field '$key' is required.");
        }
        return null;
    }
    if (mb_strlen($v) > $max) {
        throw new InvalidArgumentException("Field '$key' is too long (max $max).");
    }
    return $v;
}

function lic_date(string $key): ?string
{
    $v = trim((string)($_POST[$key] ?? ''));
    if ($v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        throw new InvalidArgumentException("Field '$key' is not a valid date.");
    }
    return $v;
}

function lic_url(string $key): ?string
{
    $v = lic_text($key, 2048);
    if ($v === null) {
        return null;
    }
    $u = parse_url($v);
    if ($u === false || empty($u['host']) || !in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true)) {
        throw new InvalidArgumentException("Field '$key' must be an http(s) URL.");
    }
    return $v;
}

function lic_choice(string $key, array $allowed): string
{
    $v = (string)($_POST[$key] ?? '');
    if (!isset($allowed[$v])) {
        throw new InvalidArgumentException("Field '$key' has an invalid value.");
    }
    return $v;
}

$pdo    = db();
$action = (string)($_POST['action'] ?? '');
$id     = (int)($_POST['id'] ?? 0);

try {
    switch ($action) {
        case 'save_licensor':
            $vals = [
                lic_text('name', 190, true),
                lic_url('website'),
                lic_url('account_url'),
                lic_text('contact', 255),
                lic_text('note', 65000),
            ];
            if ($id > 0) {
                $pdo->prepare('UPDATE licensors SET name = ?, website = ?, account_url = ?, contact = ?, note = ? WHERE id = ?')
                    ->execute([...$vals, $id]);
            } else {
                $pdo->prepare('INSERT INTO licensors (name, website, account_url, contact, note) VALUES (?,?,?,?,?)')
                    ->execute($vals);
            }
            lic_back('', 'ok', 'Licensor saved.');

        case 'delete_licensor':
            $pdo->prepare('DELETE FROM licensors WHERE id = ?')->execute([$id]);
            lic_back('', 'ok', 'Licensor deleted.');

        case 'save_license':
            $from  = lic_date('valid_from');
            $until = lic_date('valid_until');
            if ($from !== null && $until !== null && $until < $from) {
                throw new InvalidArgumentException("'Valid until' is before 'Valid from'.");
            }
            $cols = [
                'licensor_id'       => (int)($_POST['licensor_id'] ?? 0),
                'label'             => lic_text('label', 190, true),
                'kind'              => lic_choice('kind', LICENSE_KINDS),
                'reference'         => lic_text('reference', 190),
                'tier'              => lic_text('tier', 100),
                'purchased_on'      => lic_date('purchased_on'),
                'valid_from'        => $from,
                'valid_until'       => $until,
                'spdx_id'           => lic_text('spdx_id', 100),
                'attribution_text'  => lic_text('attribution_text', 500),
                'restrictions'      => lic_text('restrictions', 65000),
                'legal_approved_on' => lic_date('legal_approved_on'),
                'legal_approved_by' => lic_text('legal_approved_by', 190),
                'validity_status'   => lic_choice('validity_status', LICENSE_VALIDITY),
                'validity_note'     => lic_text('validity_note', 500),
                'note'              => lic_text('note', 65000),
            ];
            if ($id > 0) {
                $set = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($cols)));
                $pdo->prepare("UPDATE licenses SET $set WHERE id = ?")->execute([...array_values($cols), $id]);
            } else {
                $names = implode(', ', array_keys($cols));
                $marks = implode(', ', array_fill(0, count($cols), '?'));
                $pdo->prepare("INSERT INTO licenses ($names) VALUES ($marks)")->execute(array_values($cols));
                $id = (int)$pdo->lastInsertId();
            }
            lic_back('license=' . $id, 'ok', 'License saved. ID: ' . $id);

        case 'delete_license':
            $pdo->prepare('DELETE FROM licenses WHERE id = ?')->execute([$id]);
            lic_back('', 'ok', 'License deleted.');

        case 'add_link':
            $licenseId = (int)($_POST['license_id'] ?? 0);
            $url       = lic_text('url', 2048, true);
            if (!license_valid_link($url)) {
                throw new InvalidArgumentException('The link must be an http(s) URL on an allowed host.');
            }
            $pdo->prepare('INSERT INTO license_links (license_id, url, label, doc_type, note, last_checked_on) VALUES (?,?,?,?,?,?)')
                ->execute([
                    $licenseId, $url, lic_text('label', 190, true),
                    lic_choice('doc_type', LICENSE_DOC_TYPES), lic_text('note', 255), lic_date('last_checked_on'),
                ]);
            lic_back('license=' . $licenseId, 'ok', 'Link added.');

        case 'delete_link':
            $st = $pdo->prepare('SELECT license_id FROM license_links WHERE id = ?');
            $st->execute([$id]);
            $licenseId = (int)$st->fetchColumn();
            $pdo->prepare('DELETE FROM license_links WHERE id = ?')->execute([$id]);
            lic_back('license=' . $licenseId, 'ok', 'Link deleted.');

        default:
            http_response_code(400);
            exit('Unknown action');
    }
} catch (InvalidArgumentException $e) {
    $back = in_array($action, ['save_license', 'add_link'], true)
        ? 'license=' . ($id > 0 ? $id : (($_POST['license_id'] ?? '') !== '' ? (int)$_POST['license_id'] : 'new'))
        : ($action === 'save_licensor' ? 'licensor=' . ($id > 0 ? $id : 'new') : '');
    lic_back($back, 'err', $e->getMessage());
} catch (PDOException $e) {
    $code = (int)($e->errorInfo[1] ?? 0);
    $msg  = match ($code) {
        1062    => 'This name already exists.',
        1451    => 'Still in use: remove the assigned licenses or tracks first.',
        1452    => 'The selected licensor does not exist.',
        default => 'Database error.',
    };
    lic_back('', 'err', $msg);
}
