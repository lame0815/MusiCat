<?php
declare(strict_types=1);

// Single place to adapt if your auth.php uses a different admin check
function base_settings_is_admin(): bool
{
    return auth_can('base_settings');
}

function base_settings_csrf(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (empty($_SESSION['base_settings_csrf'])) {
        $_SESSION['base_settings_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['base_settings_csrf'];
}

/*
 * Types: int, float, bool, string, path, appdir (relative to the app folder),
 *        list (comma separated), map (key=Label), nmap (key=number)
 * optional: empty value = constant is not defined (built-in default of the code applies)
 * empty:    list/map/string may be empty
 */
function base_settings_defs(): array
{
    static $defs = null;
    if ($defs !== null) {
        return $defs;
    }
    $defs = [
        'MUSIC_ROOT' => ['group' => 'Library', 'type' => 'path', 'default' => '',
            'label' => 'Music root folder', 'help' => 'Folder that is scanned for music files.'],
        'PER_PAGE' => ['group' => 'Library', 'type' => 'int', 'default' => 50, 'min' => 5, 'max' => 500,
            'label' => 'Rows per page', 'help' => ''],
        'TYP_VALUES' => ['group' => 'Library', 'type' => 'map',
            'default' => ['music' => 'Music', 'sfx' => 'SFX', 'unknown' => 'Unknown'],
            'label' => 'Track types', 'help' => 'One key=Label per line. Keys are stored in the database.'],
        'TAG_CATS' => ['group' => 'Library', 'type' => 'map',
            'default' => ['mood' => 'Mood', 'stil' => 'Style', 'szene' => 'Scene', 'setting' => 'Setting'],
            'label' => 'Tag categories', 'help' => 'One key=Label per line.'],
        'TAG_INLINE_EDIT' => ['group' => 'Library', 'type' => 'list', 'default' => ['stil', 'mood'], 'empty' => true,
            'label' => 'Tag categories editable in the list', 'help' => 'Comma separated category keys.'],
        'LICENSES' => ['group' => 'Library', 'type' => 'list',
            'default' => ['frei', 'lizenziert', 'unklar', 'privat'],
            'label' => 'License values', 'help' => 'Values as stored in the database.'],

        'THUMB_DIR' => ['group' => 'Thumbnails', 'type' => 'appdir', 'default' => 'thumbdata',
            'label' => 'Thumbnail folder', 'help' => 'Relative to the application folder, or an absolute path.'],
        'THUMB_URL' => ['group' => 'Thumbnails', 'type' => 'string', 'default' => 'thumbdata',
            'label' => 'Thumbnail URL', 'help' => ''],
        'THUMB_MAX_BYTES' => ['group' => 'Thumbnails', 'type' => 'int', 'default' => null, 'optional' => true, 'min' => 1024,
            'label' => 'Max bytes per thumbnail', 'help' => 'Scanner default is 32768.'],
        'THUMB_MAX_DIM' => ['group' => 'Thumbnails', 'type' => 'int', 'default' => null, 'optional' => true, 'min' => 16, 'max' => 4000,
            'label' => 'Max thumbnail edge (px)', 'help' => 'Scanner default is 300.'],
        'THUMB_MAX_SOURCE_BYTES' => ['group' => 'Thumbnails', 'type' => 'int', 'default' => null, 'optional' => true, 'min' => 1024,
            'label' => 'Max source image bytes', 'help' => 'Larger images are ignored. Scanner default is 5242880.'],
        'THUMB_COVER_NAMES' => ['group' => 'Thumbnails', 'type' => 'list', 'default' => null, 'optional' => true,
            'label' => 'Cover file names', 'help' => 'Comma separated, e.g. cover, folder, front.'],

        'PHP_CLI' => ['group' => 'Scanner', 'type' => 'path', 'default' => null, 'optional' => true,
            'label' => 'PHP command line binary', 'help' => 'e.g. /usr/local/bin/php'],
        'SCAN_STATE_DIR' => ['group' => 'Scanner', 'type' => 'appdir', 'default' => null, 'optional' => true,
            'label' => 'Scan state folder', 'help' => 'Status, lock file and log. Relative to the application folder, or absolute.'],
        'AI_COMMENT_TERMS' => ['group' => 'Scanner', 'type' => 'list', 'default' => ['suno', 'udio'], 'empty' => true,
            'label' => 'AI terms in ID3 comment', 'help' => 'A match sets tracks.ai = 1.'],

        'SIMILAR_LIMIT' => ['group' => 'Similar tracks', 'type' => 'int', 'default' => 12, 'min' => 1, 'max' => 100,
            'label' => 'Number of results', 'help' => ''],
        'SIMILAR_CANDIDATES' => ['group' => 'Similar tracks', 'type' => 'int', 'default' => 400, 'min' => 10, 'max' => 5000,
            'label' => 'Max candidates per query', 'help' => ''],
        'SIMILAR_MIN_SCORE' => ['group' => 'Similar tracks', 'type' => 'float', 'default' => 0.40, 'min' => 0, 'max' => 1,
            'label' => 'Minimum score', 'help' => '0 to 1.'],
        'SIMILAR_BPM_TOLERANCE' => ['group' => 'Similar tracks', 'type' => 'float', 'default' => 0.12, 'min' => 0.01, 'max' => 1,
            'label' => 'BPM tolerance', 'help' => '0.12 = 12 % deviation gives score 0.'],
        'SIMILAR_INTENSITY_RANGE' => ['group' => 'Similar tracks', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 100,
            'label' => 'Intensity scale size', 'help' => ''],
        'SIMILAR_WEIGHTS' => ['group' => 'Similar tracks', 'type' => 'nmap',
            'default' => ['tags' => 0.45, 'bpm' => 0.20, 'key' => 0.10, 'intensity' => 0.15, 'vocals' => 0.10],
            'label' => 'Score weights', 'help' => 'One key=number per line.'],
        'SIMILAR_TAG_WEIGHTS' => ['group' => 'Similar tracks', 'type' => 'nmap',
            'default' => ['mood' => 3, 'stil' => 3, 'szene' => 1, 'setting' => 1],
            'label' => 'Tag category weights', 'help' => 'One key=number per line.'],

        'DOWNLOAD_ADD_HASH' => ['group' => 'Downloads', 'type' => 'bool', 'default' => true,
            'label' => 'Append hash to download file name', 'help' => 'e.g. "Song [a1b2c3d4e5f6].wav"'],
        'DOWNLOAD_HASH_LENGTH' => ['group' => 'Downloads', 'type' => 'int', 'default' => 12, 'min' => 1, 'max' => 64,
            'label' => 'Hash length in file name', 'help' => '1 to 64 characters.'],

        'PRODUCTION_IMPORT_FPS' => ['group' => 'Production import', 'type' => 'float', 'default' => 30.0, 'min' => 1, 'max' => 120,
            'label' => 'Default frame rate', 'help' => ''],
        'PRODUCTION_IMPORT_START' => ['group' => 'Production import', 'type' => 'string', 'default' => '01:00:00:00',
            'pattern' => '~^\d{2}:\d{2}:\d{2}:\d{2}$~', 'pattern_msg' => 'Use HH:MM:SS:FF',
            'label' => 'Default timeline start', 'help' => 'HH:MM:SS:FF'],
        'PRODUCTION_IMPORT_MAX_BYTES' => ['group' => 'Production import', 'type' => 'int', 'default' => 2097152, 'min' => 1024,
            'label' => 'Max upload size (bytes)', 'help' => ''],
        'PRODUCTION_IMPORT_MERGE_GAP' => ['group' => 'Production import', 'type' => 'float', 'default' => 1.0, 'min' => 0, 'max' => 3600,
            'label' => 'Merge gap (seconds)', 'help' => 'Segments of the same clip on the same track closer than this are merged.'],

        'LICENSE_KINDS' => ['group' => 'Licenses', 'type' => 'map',
            'default' => ['purchase' => 'Purchase', 'subscription' => 'Subscription', 'free' => 'Free', 'own' => 'Own', 'other' => 'Other'],
            'label' => 'License kinds', 'help' => 'One key=Label per line.'],
        'LICENSE_VALIDITY' => ['group' => 'Licenses', 'type' => 'map',
            'default' => ['unknown' => 'Unknown', 'legal_review' => 'Legal review', 'approved' => 'Approved', 'dispute' => 'Dispute', 'blocked' => 'Blocked'],
            'label' => 'License validity states', 'help' => 'One key=Label per line.'],
        'LICENSE_DOC_TYPES' => ['group' => 'Licenses', 'type' => 'map',
            'default' => ['contract' => 'Contract', 'invoice' => 'Invoice', 'certificate' => 'Certificate', 'terms' => 'Terms', 'correspondence' => 'Correspondence', 'other' => 'Other'],
            'label' => 'Document types', 'help' => 'One key=Label per line.'],
        'LICENSE_HIDDEN_STATUSES' => ['group' => 'Licenses', 'type' => 'list', 'default' => ['blocked'], 'empty' => true,
            'label' => 'Hidden from the list by default', 'help' => 'Comma separated validity keys.'],
        'LICENSE_NO_DOWNLOAD' => ['group' => 'Licenses', 'type' => 'list', 'default' => ['blocked'], 'empty' => true,
            'label' => 'Download refused', 'help' => 'Administrators are excepted.'],
        'LICENSE_WARN_STATUSES' => ['group' => 'Licenses', 'type' => 'list', 'default' => ['dispute', 'blocked'], 'empty' => true,
            'label' => 'Show a warning', 'help' => ''],
        'LICENSE_LINK_HOSTS' => ['group' => 'Licenses', 'type' => 'list', 'default' => [], 'empty' => true,
            'label' => 'Allowed link hosts', 'help' => 'e.g. contoso.sharepoint.com. Empty = any http(s) host.'],
    ];
    return $defs;
}

function base_settings_ensure_table(PDO $db): void
{
    $db->exec(
        'CREATE TABLE IF NOT EXISTS base_settings (
            setting_key   VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

function base_settings_stored(PDO $db): array
{
    $out = [];
    foreach ($db->query('SELECT setting_key, setting_value FROM base_settings') as $r) {
        $out[$r['setting_key']] = json_decode((string)$r['setting_value'], true);
    }
    return $out;
}

function base_settings_cast(array $def, $v)
{
    switch ($def['type']) {
        case 'int':   return is_numeric($v) ? (int)$v : $def['default'];
        case 'float': return is_numeric($v) ? (float)$v : $def['default'];
        case 'bool':  return (bool)$v;
        case 'list':
        case 'map':
        case 'nmap':  return is_array($v) ? $v : $def['default'];
        default:      return is_string($v) ? $v : $def['default'];
    }
}

function base_settings_resolve_dir(string $p): string
{
    if (preg_match('~^([A-Za-z]:[\\\\/]|[\\\\/])~', $p)) {
        return rtrim($p, '/\\');
    }
    return dirname(__DIR__) . '/' . trim($p, '/\\');
}

function base_settings_load(): void
{
    try {
        $stored = base_settings_stored(db());
    } catch (Throwable $e) {
        $stored = [];   // table missing: defaults apply
    }
    foreach (base_settings_defs() as $key => $def) {
        if (defined($key)) {
            continue;
        }
        $val = array_key_exists($key, $stored) && $stored[$key] !== null
            ? base_settings_cast($def, $stored[$key])
            : $def['default'];
        if ($val === null || ($val === '' && !empty($def['optional']))) {
            continue;
        }
        if ($def['type'] === 'appdir') {
            $val = base_settings_resolve_dir((string)$val);
        }
        define($key, $val);
    }
}

function base_settings_to_text(array $def, $v): string
{
    if ($v === null) {
        return '';
    }
    switch ($def['type']) {
        case 'bool': return $v ? '1' : '0';
        case 'list': return implode(', ', $v);
        case 'map':
        case 'nmap':
            $lines = [];
            foreach ($v as $k => $x) {
                $lines[] = $k . '=' . $x;
            }
            return implode("\n", $lines);
        default: return (string)$v;
    }
}

function base_settings_range(array $def, $v)
{
    if (isset($def['min']) && $v < $def['min']) {
        throw new InvalidArgumentException('Minimum is ' . $def['min']);
    }
    if (isset($def['max']) && $v > $def['max']) {
        throw new InvalidArgumentException('Maximum is ' . $def['max']);
    }
    return $v;
}

// Validates a form value; returns the typed value (null = remove, use default)
function base_settings_parse(array $def, string $raw)
{
    $raw = trim($raw);
    if ($raw === '' && !empty($def['optional'])) {
        return null;
    }
    switch ($def['type']) {
        case 'int':
            if (filter_var($raw, FILTER_VALIDATE_INT) === false) {
                throw new InvalidArgumentException('Enter a whole number');
            }
            return base_settings_range($def, (int)$raw);

        case 'float':
            $raw = str_replace(',', '.', $raw);
            if (!is_numeric($raw)) {
                throw new InvalidArgumentException('Enter a number');
            }
            return base_settings_range($def, (float)$raw);

        case 'bool':
            return $raw === '1';

        case 'string':
        case 'path':
        case 'appdir':
            if ($raw === '' && empty($def['empty']) && $def['default'] !== '') {
                throw new InvalidArgumentException('A value is required');
            }
            if (strlen($raw) > 255) {
                throw new InvalidArgumentException('Maximum length is 255');
            }
            if (isset($def['pattern']) && !preg_match($def['pattern'], $raw)) {
                throw new InvalidArgumentException($def['pattern_msg'] ?? 'Invalid format');
            }
            return $raw;

        case 'list':
            $items = array_filter(array_map('trim', explode(',', str_replace("\n", ',', $raw))), fn($s) => $s !== '');
            $items = array_values(array_unique($items));
            if (!$items && empty($def['empty'])) {
                throw new InvalidArgumentException('At least one entry is required');
            }
            return $items;

        case 'map':
        case 'nmap':
            $out = [];
            foreach (preg_split('~\R~', $raw) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $p = strpos($line, '=');
                if ($p === false) {
                    throw new InvalidArgumentException('Use one key=value per line');
                }
                $k = trim(substr($line, 0, $p));
                $v = trim(substr($line, $p + 1));
                if (!preg_match('~^[A-Za-z0-9_\-]{1,32}$~', $k)) {
                    throw new InvalidArgumentException('Invalid key "' . $k . '"');
                }
                if ($def['type'] === 'map') {
                    if ($v === '') {
                        throw new InvalidArgumentException('Label missing for "' . $k . '"');
                    }
                    $out[$k] = $v;
                } else {
                    $v = str_replace(',', '.', $v);
                    if (!is_numeric($v)) {
                        throw new InvalidArgumentException('Number expected for "' . $k . '"');
                    }
                    $out[$k] = (float)$v;
                }
            }
            if (!$out && empty($def['empty'])) {
                throw new InvalidArgumentException('At least one entry is required');
            }
            return $out;
    }
    throw new InvalidArgumentException('Unknown type');
}
