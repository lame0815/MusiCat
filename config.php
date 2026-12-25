<?php
declare(strict_types=1);
require 'db.php';


const SETUP_REQUIRED_TABLES = ['tracks'];


// Thumbnails (Scanner) � alle Werte optional
// const THUMB_MAX_BYTES        = 32768;     // h�chstens so gro� pro Thumb
// const THUMB_MAX_DIM          = 300;       // maximale Kantenl�nge in Pixeln
// const THUMB_MAX_SOURCE_BYTES = 5242880;   // gr��ere Quellbilder werden ignoriert
// const THUMB_DIR              = __DIR__ . '/thumbdata';
// const THUMB_COVER_NAMES      = ['cover', 'folder', 'front', 'albumart', 'album']



const AUTH_IDLE_TIMEOUT = 28800;        // Sekunden Inaktivit�t bis zur Abmeldung (0 = aus)
const AUTH_FORCE_SECURE_COOKIE = false; // true hinter HTTPS-Proxy, wenn PHP kein HTTPS erkennt

// const PHP_CLI         = '/usr/local/bin/php';   // Pfad zum PHP-Kommandozeilenprogramm
// const SCAN_STATE_DIR  = __DIR__ . '/scandata';  // Status, Sperrdatei, Log



const PER_PAGE         = 50;
const TYP_VALUES       = ['music' => 'Music', 'sfx' => 'SFX', 'unknown' => 'Unknown'];
const TAG_CATS         = ['mood' => 'Mood', 'stil' => 'Style', 'szene' => 'Scene', 'setting' => 'Setting'];
const TAG_INLINE_EDIT  = ['stil', 'mood'];                 // categories editable in the list
const LICENSES         = ['frei', 'lizenziert', 'unklar', 'privat'];   // values as stored in the database
const THUMB_DIR        = __DIR__ . '/thumbdata';
const THUMB_URL        = 'thumbdata';

// Similar tracks
const SIMILAR_LIMIT           = 12;
const SIMILAR_CANDIDATES      = 400;    // max candidates per query
const SIMILAR_MIN_SCORE       = 0.40;   // 0..1
const SIMILAR_BPM_TOLERANCE   = 0.12;   // 12 % deviation = score 0
const SIMILAR_INTENSITY_RANGE = 5;      // size of your intensity scale
const SIMILAR_WEIGHTS         = ['tags' => 0.45, 'bpm' => 0.20, 'key' => 0.10, 'intensity' => 0.15, 'vocals' => 0.10];
const SIMILAR_TAG_WEIGHTS     = ['mood' => 3, 'stil' => 3, 'szene' => 1, 'setting' => 1];
const QUICK_TAG_CATS = ['stil', 'mood', 'szene', 'setting', 'instrument'];

// Tag administration (tags.php)
const TAG_NAME_MAX = 100;
const TAG_ADMIN_CATS = [
    'mood'       => 'Mood',
    'stil'       => 'Style (Genre)',
    'szene'      => 'Scene',
    'setting'    => 'Setting',
    'instrument' => 'Instrument',
];


// Terms searched for in the ID3 comment; a match sets tracks.ai = 1
const AI_COMMENT_TERMS = ['suno', 'udio'];

// Downloads: append the content hash to the file name, e.g. "Song [a1b2c3d4e5f6].wav"
// Set to false to keep the original file name.
define('DOWNLOAD_ADD_HASH', true);
// Number of hash characters used in the file name (1-64)
define('DOWNLOAD_HASH_LENGTH', 12);


// Cue sheet import (DaVinci Resolve "EDL with audio")
define('PRODUCTION_IMPORT_FPS', 30);
define('PRODUCTION_IMPORT_START', '01:00:00:00');
define('PRODUCTION_IMPORT_MAX_BYTES', 2 * 1024 * 1024);
// Segments of the same clip on the same track closer than this (seconds) are merged
define('PRODUCTION_IMPORT_MERGE_GAP', 1.0);


// ---------- Licenses ----------
const LICENSE_KINDS = [
    'purchase' => 'Purchase', 'subscription' => 'Subscription',
    'free' => 'Free', 'own' => 'Own', 'other' => 'Other',
];
const LICENSE_VALIDITY = [
    'unknown' => 'Unknown', 'legal_review' => 'Legal review',
    'approved' => 'Approved', 'dispute' => 'Dispute', 'blocked' => 'Blocked',
];
const LICENSE_DOC_TYPES = [
    'contract' => 'Contract', 'invoice' => 'Invoice', 'certificate' => 'Certificate',
    'terms' => 'Terms', 'correspondence' => 'Correspondence', 'other' => 'Other',
];

const LICENSE_HIDDEN_STATUSES = ['blocked'];            // hidden from the list by default
const LICENSE_NO_DOWNLOAD     = ['blocked'];            // download refused (admins excepted)
const LICENSE_WARN_STATUSES   = ['dispute', 'blocked']; // show a warning
const LICENSE_LINK_HOSTS      = [];                     // e.g. ['contoso.sharepoint.com']; empty = any http(s) host

// Clean-up page (cleanup.php)
const CLEANUP_PER_PAGE_OPTIONS = [50, 100, 200, 500];
const CLEANUP_PER_PAGE_DEFAULT = 100;

// Console tool group.php: valid BPM range for values read from file names
const GROUP_BPM_MIN = 20;
const GROUP_BPM_MAX = 400;


function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }
    return $pdo;
}

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function localFolderUrl(string $folder): string {
    $segments = array_filter(explode('/', str_replace('\\', '/', $folder)), fn($s) => $s !== '');
    $encoded = implode('/', array_map('rawurlencode', $segments));
    return rtrim(LOCAL_BASE_URL, '/') . ($encoded !== '' ? '/' . $encoded : '');
}

function localFolderPath(string $folder): string {
    $base = LOCAL_BASE_PATH;
    if ($base === '') {
        $base = preg_replace('~^[a-z][a-z0-9+.-]*:(//)?/?~i', '', LOCAL_BASE_URL);
        $base = rawurldecode($base);
    }
    $base = rtrim(str_replace('/', '\\', $base), '\\');
    $folder = trim(str_replace('/', '\\', $folder), '\\');
    return $folder !== '' ? $base . '\\' . $folder : $base;
}

 