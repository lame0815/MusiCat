<?php
declare(strict_types=1);

const AUTH_ROLES = ['user' => 1, 'editor' => 2, 'admin' => 3];
const AUTH_ROLE_LABELS = ['user' => 'User', 'editor' => 'Editor', 'admin' => 'Administrator'];

/** Berechtigung => niedrigste Rolle. Unbekannte Berechtigungen sind immer verboten. */
const AUTH_PERMS = [
    'view' => 'user', 'stream' => 'user', 'download' => 'user', 'rate' => 'user',
    'edit' => 'editor', 'tag' => 'editor', 'group' => 'editor', 'production_edit' => 'editor',
    'scan' => 'admin', 'cleanup' => 'admin', 'settings' => 'editor', 'users' => 'admin',
	'license_details' => 'editor', 'license_assign' => 'editor', 'license_manage' => 'admin', 'production_delete' => 'admin', 'export_permission' => 'admin',
];

const AUTH_MAX_FAILS = 5;
const AUTH_LOCK_MINUTES = 10;
const AUTH_MIN_PASSWORD = 10;

/* ---------- Sitzung ---------- */

function auth_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (defined('AUTH_FORCE_SECURE_COOKIE') && AUTH_FORCE_SECURE_COOKIE);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_start();
}

function auth_csrf(): string
{
    auth_boot();
    if (empty($_SESSION['api_csrf'])) {
        $_SESSION['api_csrf'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['api_csrf'];
}

function auth_check_csrf(?string $token): bool
{
    return $token !== null && $token !== '' && hash_equals(auth_csrf(), $token);
}

function auth_logout(): void
{
    auth_boot();
    $_SESSION = [];
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000, 'path' => $p['path'], 'domain' => $p['domain'],
            'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    session_destroy();
}

/* ---------- Datenbank ---------- */

function auth_ensure_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    db()->exec(
        "CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            username VARCHAR(64) NOT NULL,
            email VARCHAR(255) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('user','editor','admin') NOT NULL DEFAULT 'user',
            active TINYINT(1) NOT NULL DEFAULT 1,
            failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            locked_until DATETIME NULL,
            last_login DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_users_username (username),
            UNIQUE KEY uq_users_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function auth_has_users(): bool
{
    auth_ensure_schema();
    return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

/* ---------- Passw�rter ---------- */

function auth_algo(): array
{
    if (defined('PASSWORD_ARGON2ID')) {
        return [PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]];
    }
    return [PASSWORD_BCRYPT, ['cost' => 12]];
}

function auth_hash(string $password): string
{
    [$algo, $opts] = auth_algo();
    return password_hash($password, $algo, $opts);
}

function auth_dummy_hash(): string
{
    static $h = null;
    return $h ??= auth_hash(bin2hex(random_bytes(8)));
}

function auth_validate_password(string $pw): ?string
{
    if (mb_strlen($pw) < AUTH_MIN_PASSWORD) {
        return 'Das Passwort muss mindestens ' . AUTH_MIN_PASSWORD . ' Zeichen lang sein.';
    }
    if (strlen($pw) > 256) {
        return 'Das Passwort ist zu lang.';
    }
    return null;
}

/* ---------- Admin aus config.php ---------- */

function auth_config_admin_name(): ?string
{
    if (!defined('ADMIN_PASSWORD') || (string)ADMIN_PASSWORD === '') {
        return null;
    }
    return (defined('ADMIN_USERNAME') && (string)ADMIN_USERNAME !== '') ? (string)ADMIN_USERNAME : 'admin';
}

/** Erzwingt Konto, Rolle und Passwort des Admins gem�� ADMIN_PASSWORD. */
function auth_sync_admin(): void
{
    $name = auth_config_admin_name();
    if ($name === null) {
        return;
    }
    auth_ensure_schema();
    $pw = (string)ADMIN_PASSWORD;
    $pdo = db();
    $st = $pdo->prepare('SELECT id, password_hash, role, active FROM users WHERE username = ?');
    $st->execute([$name]);
    $u = $st->fetch();
    if (!$u) {
        $email = defined('ADMIN_EMAIL') && (string)ADMIN_EMAIL !== '' ? (string)ADMIN_EMAIL : 'admin@localhost';
        $pdo->prepare("INSERT INTO users (username, email, password_hash, role, active) VALUES (?, ?, ?, 'admin', 1)")
            ->execute([$name, $email, auth_hash($pw)]);
        return;
    }
    if ($u['role'] !== 'admin' || (int)$u['active'] !== 1 || !password_verify($pw, $u['password_hash'])) {
        $pdo->prepare("UPDATE users SET password_hash = ?, role = 'admin', active = 1 WHERE id = ?")
            ->execute([auth_hash($pw), $u['id']]);
    }
}

/* ---------- Anmeldung ---------- */

/** Liefert eine Fehlermeldung oder null bei Erfolg. */
function auth_login(string $username, string $password): ?string
{
    auth_boot();
    auth_sync_admin();
    $generic = 'Benutzername oder Passwort falsch.';
    $pdo = db();

    $st = $pdo->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute([trim($username)]);
    $u = $st->fetch();

    if (!$u) {
        password_verify($password, auth_dummy_hash());
        return $generic;
    }
    if ($u['locked_until'] !== null && strtotime((string)$u['locked_until']) > time()) {
        return 'Zu viele Fehlversuche. Bitte sp�ter erneut versuchen.';
    }

    $ok = password_verify($password, $u['password_hash']);
    if (!$ok || (int)$u['active'] !== 1) {
        $fails = (int)$u['failed_logins'] + 1;
        $lock = $fails >= AUTH_MAX_FAILS ? date('Y-m-d H:i:s', time() + AUTH_LOCK_MINUTES * 60) : null;
        $pdo->prepare('UPDATE users SET failed_logins = ?, locked_until = ? WHERE id = ?')
            ->execute([$lock !== null ? 0 : $fails, $lock, $u['id']]);
        return $generic;
    }

    [$algo, $opts] = auth_algo();
    if (password_needs_rehash($u['password_hash'], $algo, $opts)) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([auth_hash($password), $u['id']]);
    }
    $pdo->prepare('UPDATE users SET failed_logins = 0, locked_until = NULL, last_login = NOW() WHERE id = ?')
        ->execute([$u['id']]);

    session_regenerate_id(true);
    unset($_SESSION['api_csrf']);
    $_SESSION['auth_uid'] = (int)$u['id'];
    $_SESSION['auth_seen'] = time();
    return null;
}

/** Aktueller Benutzer (id, username, email, role) oder null. */
function auth_user(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    auth_boot();
    $uid = (int)($_SESSION['auth_uid'] ?? 0);
    if ($uid <= 0) {
        return $cache = null;
    }
    $ttl = defined('AUTH_IDLE_TIMEOUT') ? (int)AUTH_IDLE_TIMEOUT : 28800;
    if ($ttl > 0 && (time() - (int)($_SESSION['auth_seen'] ?? 0)) > $ttl) {
        auth_logout();
        return $cache = null;
    }
    $st = db()->prepare('SELECT id, username, email, role, active FROM users WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch();
    if (!$u || (int)$u['active'] !== 1) {
        auth_logout();
        return $cache = null;
    }
    $_SESSION['auth_seen'] = time();
    return $cache = $u;
}

/* ---------- Rechtepr�fung (hier einbinden) ---------- */

function auth_can(string $perm, ?array $user = null): bool
{
    $user ??= auth_user();
    $need = AUTH_PERMS[$perm] ?? null;
    if ($user === null || $need === null) {
        return false;
    }
    return (AUTH_ROLES[$user['role']] ?? 0) >= AUTH_ROLES[$need];
}

function auth_json_error(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function auth_safe_next(string $next): string
{
    if ($next === '' || preg_match('~[\r\n]~', $next)
        || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $next) || str_starts_with($next, '/\\') || str_starts_with($next, '\\')) {
        return 'index.php';
    }
    return $next;
}

/** Seiten: leitet auf login.php um bzw. beendet mit 403. API ($json = true): JSON mit 401/403. */
function auth_require(string $perm, bool $json = false): array
{
    $u = auth_user();
    if ($u === null) {
        if ($json) {
            auth_json_error(401, 'Nicht angemeldet.');
        }
        header('Location: login.php?next=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? 'index.php')));
        exit;
    }
    if (!auth_can($perm, $u)) {
        if ($json) {
            auth_json_error(403, 'Keine Berechtigung.');
        }
        http_response_code(403);
        exit('Keine Berechtigung.');
    }
    return $u;
}

function auth_require_api(string $perm): array
{
    return auth_require($perm, true);
}

/* ---------- Benutzerverwaltung (f�r users.php, Recht "users") ---------- */

function auth_user_list(): array
{
    auth_ensure_schema();
    return db()->query(
        'SELECT id, username, email, role, active, last_login, created_at FROM users ORDER BY username'
    )->fetchAll();
}

function auth_user_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function auth_other_admins(int $exceptId): int
{
    $st = db()->prepare("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND id <> ?");
    $st->execute([$exceptId]);
    return (int)$st->fetchColumn();
}

function auth_user_create(string $username, string $email, string $password, string $role): ?string
{
    $username = trim($username);
    $email = trim($email);
    if (!preg_match('/^[A-Za-z0-9._-]{3,64}$/', $username)) {
        return 'Benutzername: 3�64 Zeichen (Buchstaben, Ziffern, Punkt, Unter- und Bindestrich).';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        return 'Ung�ltige E-Mail-Adresse.';
    }
    if (!isset(AUTH_ROLES[$role])) {
        return 'Ung�ltige Rolle.';
    }
    if (($e = auth_validate_password($password)) !== null) {
        return $e;
    }
    auth_ensure_schema();
    try {
        db()->prepare('INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, ?)')
            ->execute([$username, $email, auth_hash($password), $role]);
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {
            return 'Benutzername oder E-Mail-Adresse ist bereits vergeben.';
        }
        throw $ex;
    }
    return null;
}

function auth_user_update(int $id, string $email, string $role, bool $active): ?string
{
    $cur = auth_user_get($id);
    if (!$cur) {
        return 'Benutzer nicht gefunden.';
    }
    $email = trim($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        return 'Ung�ltige E-Mail-Adresse.';
    }
    if (!isset(AUTH_ROLES[$role])) {
        return 'Ung�ltige Rolle.';
    }
    if ($cur['username'] === auth_config_admin_name() && ($role !== 'admin' || !$active)) {
        return 'Dieses Konto wird �ber ADMIN_PASSWORD in der config.php als Administrator gef�hrt.';
    }
    if ($cur['role'] === 'admin' && ($role !== 'admin' || !$active) && auth_other_admins($id) === 0) {
        return 'Der letzte aktive Administrator kann nicht herabgestuft oder deaktiviert werden.';
    }
    try {
        db()->prepare('UPDATE users SET email = ?, role = ?, active = ? WHERE id = ?')
            ->execute([$email, $role, $active ? 1 : 0, $id]);
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {
            return 'Diese E-Mail-Adresse ist bereits vergeben.';
        }
        throw $ex;
    }
    return null;
}

function auth_user_set_password(int $id, string $password): ?string
{
    $cur = auth_user_get($id);
    if (!$cur) {
        return 'Benutzer nicht gefunden.';
    }
    if ($cur['username'] === auth_config_admin_name()) {
        return 'Das Passwort dieses Kontos wird �ber ADMIN_PASSWORD in der config.php gesetzt.';
    }
    if (($e = auth_validate_password($password)) !== null) {
        return $e;
    }
    db()->prepare('UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = NULL WHERE id = ?')
        ->execute([auth_hash($password), $id]);
    return null;
}

function auth_user_delete(int $id): ?string
{
    $cur = auth_user_get($id);
    if (!$cur) {
        return 'Benutzer nicht gefunden.';
    }
    if ($cur['username'] === auth_config_admin_name()) {
        return 'Das Konto aus ADMIN_PASSWORD kann nicht gel�scht werden.';
    }
    if ($cur['role'] === 'admin' && auth_other_admins($id) === 0) {
        return 'Der letzte aktive Administrator kann nicht gel�scht werden.';
    }
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    return null;
}


/* ---------- Eigenes Konto (account.php) ---------- */

function auth_verify_current(int $id, string $password): bool
{
    $u = auth_user_get($id);
    return $u !== null && password_verify($password, $u['password_hash']);
}

function auth_change_email(int $id, string $email, string $currentPassword): ?string
{
    if (!auth_verify_current($id, $currentPassword)) {
        return 'Das aktuelle Passwort ist falsch.';
    }
    $email = trim($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
        return 'Ung�ltige E-Mail-Adresse.';
    }
    try {
        db()->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$email, $id]);
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {
            return 'Diese E-Mail-Adresse ist bereits vergeben.';
        }
        throw $ex;
    }
    return null;
}

function auth_change_password(int $id, string $current, string $new, string $confirm): ?string
{
    $u = auth_user_get($id);
    if (!$u) {
        return 'Benutzer nicht gefunden.';
    }
    if ($u['username'] === auth_config_admin_name()) {
        return 'Das Passwort dieses Kontos wird �ber ADMIN_PASSWORD in der config.php gesetzt.';
    }
    if (!password_verify($current, $u['password_hash'])) {
        return 'Das aktuelle Passwort ist falsch.';
    }
    if ($new !== $confirm) {
        return 'Die neuen Passw�rter stimmen nicht �berein.';
    }
    if (($e = auth_validate_password($new)) !== null) {
        return $e;
    }
    db()->prepare('UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = NULL WHERE id = ?')
        ->execute([auth_hash($new), $id]);
    session_regenerate_id(true);
    return null;
}