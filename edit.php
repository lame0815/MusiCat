<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

auth_require('cleanup');

// Labels are English; the stored values (array keys) stay unchanged.
// All tag categories are edited live via group_items_api.php (toggle_tag).
const TAG_EDIT_CATS = ['stil' => 'Style', 'mood' => 'Mood', 'szene' => 'Scene', 'setting' => 'Setting', 'instrument' => 'Instruments'];
const STATUS_OPTS   = ['neu' => 'New', 'getestet' => 'Tested', 'favorit' => 'Favorite', 'aussortiert' => 'Rejected'];
const VOCALS_OPTS   = ['instrumental' => 'Instrumental', 'chor' => 'Choir', 'gesang' => 'Vocals'];
const PROGRESS_OPTS = ['konstant' => 'Constant', 'aufbau' => 'Build-up', 'hoehepunkt' => 'Climax', 'ausklang' => 'Outro', 'wechselnd' => 'Changing'];
const TYP_OPTS      = ['music' => 'Music', 'sfx' => 'SFX'];

$id    = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$embed = isset($_GET['embed']) || isset($_POST['embed']);
$saved = isset($_GET['saved']);

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$pdo       = db();
$canAssign = auth_can('license_assign');
$canTag    = auth_can('tag');

$st = $pdo->prepare('SELECT * FROM tracks WHERE id = ?');
$st->execute([$id]);
$track = $st->fetch();
if (!$track) {
    http_response_code(404);
    exit('Entry not found.');
}

function optOrNull(mixed $v, array $allowed): ?string {
    $v = (string)$v;
    return in_array($v, $allowed, true) ? $v : null;
}
function intInRange(mixed $v, int $min, int $max): ?int {
    if ($v === '' || $v === null) {
        return null;
    }
    $n = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
    return $n === false ? null : $n;
}
function textOrNull(mixed $v, int $max): ?string {
    $v = trim((string)$v);
    return $v === '' ? null : mb_substr($v, 0, $max);
}

// Tag lists per category and the tags currently assigned to this track
$tagList = array_fill_keys(array_keys(TAG_EDIT_CATS), []);
foreach ($pdo->query('SELECT id, category, name FROM tags ORDER BY name') as $t) {
    if (isset($tagList[$t['category']])) {
        $tagList[$t['category']][] = $t;
    }
}

$s = $pdo->prepare('SELECT tag_id FROM track_tags WHERE track_id = ?');
$s->execute([$id]);
$current = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));

$tagCurrent = [];
$tagsJs     = [];
foreach (TAG_EDIT_CATS as $cat => $label) {
    $tagsJs[$cat] = [];
    foreach ($tagList[$cat] as $t) {
        $tagsJs[$cat][] = ['id' => (int)$t['id'], 'name' => $t['name']];
        if (in_array((int)$t['id'], $current, true)) {
            $tagCurrent[$cat][] = $t;
        }
    }
}

$licenseList = $pdo->query(
    'SELECT l.id, l.label, l.validity_status, o.name AS licensor
     FROM licenses l JOIN licensors o ON o.id = l.licensor_id
     ORDER BY l.id DESC'
)->fetchAll();
$licenseIds = array_map(static fn(array $l): int => (int)$l['id'], $licenseList);

$errors = [];
$data = $track;
$defaultTitle = pathinfo((string)$track['filename'], PATHINFO_FILENAME);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'Invalid security token. Please reload the page.';
    }

    $bpmRaw = trim((string)($_POST['bpm'] ?? ''));
    $intRaw = trim((string)($_POST['intensity'] ?? ''));
    $ratRaw = trim((string)($_POST['rating'] ?? ''));

    $bpm       = intInRange($bpmRaw, 1, 400);
    $intensity = intInRange($intRaw, 1, 5);
    $rating    = intInRange($ratRaw, 1, 5);
    if ($bpmRaw !== '' && $bpm === null) {
        $errors[] = 'BPM must be between 1 and 400.';
    }
    if ($intRaw !== '' && $intensity === null) {
        $errors[] = 'Intensity must be between 1 and 5.';
    }
    if ($ratRaw !== '' && $rating === null) {
        $errors[] = 'Rating must be between 1 and 5.';
    }

    $typ = optOrNull($_POST['typ'] ?? '', array_keys(TYP_OPTS));
    if ($typ === null) {
        $errors[] = 'Type must be music or sfx.';
        $typ = in_array((string)($track['typ'] ?? ''), array_keys(TYP_OPTS), true) ? (string)$track['typ'] : 'music';
    }

    $loop = (string)($_POST['is_loopable'] ?? '');
    $isLoopable = $loop === '1' ? 1 : ($loop === '0' ? 0 : null);

    // License and block fields are only changed with the license_assign permission
    if ($canAssign) {
        $licenseId = intInRange($_POST['license_id'] ?? '', 1, PHP_INT_MAX);
        if ($licenseId !== null && !in_array($licenseId, $licenseIds, true)) {
            $errors[] = 'The selected license does not exist.';
            $licenseId = null;
        }
        $blocked   = isset($_POST['blocked']) ? 1 : 0;
        $blockNote = textOrNull($_POST['block_note'] ?? '', 500);
    } else {
        $licenseId = $track['license_id'] !== null ? (int)$track['license_id'] : null;
        $blocked   = (int)$track['blocked'];
        $blockNote = $track['block_note'];
    }

    $data = array_merge($track, [
        'title'                => textOrNull($_POST['title'] ?? '', 255),
        'composer'             => textOrNull($_POST['composer'] ?? '', 255),
        'typ'                  => $typ,
        'bpm'                  => $bpm,
        'musical_key'          => textOrNull($_POST['musical_key'] ?? '', 10),
        'intensity'            => $intensity,
        'rating'               => $rating,
        'favorite'             => isset($_POST['favorite']) ? 1 : 0,
        'ai'                   => isset($_POST['ai']) ? 1 : 0,
        'status'               => optOrNull($_POST['status'] ?? '', array_keys(STATUS_OPTS)) ?? 'neu',
        'vocals'               => optOrNull($_POST['vocals'] ?? '', array_keys(VOCALS_OPTS)) ?? 'instrumental',
        'is_loopable'          => $isLoopable,
        'progression'          => optOrNull($_POST['progression'] ?? '', array_keys(PROGRESS_OPTS)),
        'license_id'           => $licenseId,
        'blocked'              => $blocked,
        'block_note'           => $blockNote,
        'attribution_required' => isset($_POST['attribution_required']) ? 1 : 0,
        'note'                 => textOrNull($_POST['note'] ?? '', 5000),
    ]);

    if (!$errors) {
        try {
            $upd = $pdo->prepare(
                'UPDATE tracks SET
                    title = :title, composer = :composer, typ = :typ, bpm = :bpm,
                    musical_key = :musical_key, intensity = :intensity, rating = :rating,
                    favorite = :favorite, ai = :ai, status = :status, vocals = :vocals,
                    is_loopable = :is_loopable, progression = :progression,
                    license_id = :license_id, blocked = :blocked, block_note = :block_note,
                    attribution_required = :attribution_required, note = :note
                 WHERE id = :id'
            );
            $upd->execute([
                ':title' => $data['title'] ?? $defaultTitle, ':composer' => $data['composer'],
                ':typ' => $data['typ'],
                ':bpm' => $data['bpm'], ':musical_key' => $data['musical_key'],
                ':intensity' => $data['intensity'], ':rating' => $data['rating'],
                ':favorite' => $data['favorite'], ':ai' => $data['ai'], ':status' => $data['status'],
                ':vocals' => $data['vocals'], ':is_loopable' => $data['is_loopable'],
                ':progression' => $data['progression'],
                ':license_id' => $data['license_id'], ':blocked' => $data['blocked'],
                ':block_note' => $data['block_note'],
                ':attribution_required' => $data['attribution_required'],
                ':note' => $data['note'],
                ':id' => $id,
            ]);

            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            header('Location: edit.php?id=' . $id . '&saved=1' . ($embed ? '&embed=1' : ''));
            exit;
        } catch (Throwable $e) {
            $errors[] = 'Save failed: ' . $e->getMessage();
        }
    }
}

$titleValue = ($data['title'] !== null && $data['title'] !== '') ? $data['title'] : $defaultTitle;
$typValue   = in_array((string)($data['typ'] ?? ''), array_keys(TYP_OPTS), true) ? (string)$data['typ'] : 'music';

$jsConfig = json_encode(
    ['csrf' => auth_csrf(), 'tags' => $tagsJs, 'savedEmbed' => ($saved && $embed)],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion = (int)@filemtime(__DIR__ . '/edit.js');

function sel(mixed $a, mixed $b): string {
    return (string)$a === (string)$b ? 'selected' : '';
}
/** $map is value => label. */
function opts(array $map, mixed $cur, bool $empty = false): string {
    $out = $empty ? '<option value="">–</option>' : '';
    foreach ($map as $value => $label) {
        $out .= '<option value="' . h((string)$value) . '" ' . sel($cur, $value) . '>' . h((string)$label) . '</option>';
    }
    return $out;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Edit entry</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<header>
  <h2>#<?= (int)$track['id'] ?></h2>
  <div class="file"><?= h($track['rel_path']) ?></div>
  <audio controls preload="none" src="stream.php?id=<?= (int)$track['id'] ?>"></audio>
</header>
<div class="tech">
  Duration: <?= $track['duration_sec'] !== null ? h((string)round((float)$track['duration_sec'], 1)) . ' s' : '–' ?> ·
  <?= h((string)($track['samplerate'] ?? '–')) ?> Hz ·
  <?= h((string)($track['bitdepth'] ?? '–')) ?> bit ·
  <?= h((string)($track['channels'] ?? '–')) ?> channels
</div>

<?php if ($saved): ?><div class="msg ok">Saved.</div><?php endif; ?>
<?php foreach ($errors as $e): ?><div class="msg err"><?= h($e) ?></div><?php endforeach; ?>

<form method="post" action="edit.php?id=<?= (int)$id ?><?= $embed ? '&embed=1' : '' ?>">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <input type="hidden" name="id" value="<?= (int)$id ?>">
  <?php if ($embed): ?><input type="hidden" name="embed" value="1"><?php endif; ?>

  <div class="grid">
    <label class="c3">Title
      <input type="text" name="title" maxlength="255" value="<?= h($titleValue) ?>">
    </label>
    <label class="c3">Composer
      <input type="text" name="composer" maxlength="255" value="<?= h($data['composer']) ?>">
    </label>

    <label>Type
      <select name="typ"><?= opts(TYP_OPTS, $typValue) ?></select>
    </label>
    <label>BPM
      <input type="number" name="bpm" min="1" max="400" value="<?= h((string)($data['bpm'] ?? '')) ?>">
    </label>
    <label>Key
      <input type="text" name="musical_key" maxlength="10" placeholder="A minor" value="<?= h($data['musical_key']) ?>">
    </label>
    <label>Intensity (1–5)
      <input type="number" name="intensity" min="1" max="5" value="<?= h((string)($data['intensity'] ?? '')) ?>">
    </label>
    <label>Rating (1–5)
      <input type="number" name="rating" min="1" max="5" value="<?= h((string)($data['rating'] ?? '')) ?>">
    </label>
    <label>Vocals
      <select name="vocals"><?= opts(VOCALS_OPTS, $data['vocals']) ?></select>
    </label>
    <label>Progression
      <select name="progression"><?= opts(PROGRESS_OPTS, $data['progression'], true) ?></select>
    </label>

    <label>Loopable
      <select name="is_loopable">
        <option value="">unknown</option>
        <option value="1" <?= sel($data['is_loopable'], '1') ?>>yes</option>
        <option value="0" <?= $data['is_loopable'] !== null && (string)$data['is_loopable'] === '0' ? 'selected' : '' ?>>no</option>
      </select>
    </label>
    <label>Status
      <select name="status"><?= opts(STATUS_OPTS, $data['status']) ?></select>
    </label>
    <label class="inline">
      <input type="checkbox" name="favorite" value="1" <?= $data['favorite'] ? 'checked' : '' ?>> Favorite
    </label>
    <label class="inline">
      <input type="checkbox" name="attribution_required" value="1" <?= $data['attribution_required'] ? 'checked' : '' ?>> Attribution required
    </label>
    <label class="inline">
      <input type="checkbox" name="ai" value="1" <?= $data['ai'] ? 'checked' : '' ?>> AI generated
    </label>

    <label class="c3">License
      <select name="license_id" <?= $canAssign ? '' : 'disabled' ?>>
        <option value="">– none –</option>
        <?php foreach ($licenseList as $l): ?>
          <?php
            $warn = in_array($l['validity_status'], LICENSE_WARN_STATUSES, true)
                ? ' [' . (LICENSE_VALIDITY[$l['validity_status']] ?? $l['validity_status']) . ']'
                : '';
          ?>
          <option value="<?= (int)$l['id'] ?>" <?= sel($data['license_id'], $l['id']) ?>>
            #<?= (int)$l['id'] ?> – <?= h($l['label']) ?> (<?= h($l['licensor']) ?>)<?= h($warn) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="inline">
      <input type="checkbox" name="blocked" value="1" <?= $data['blocked'] ? 'checked' : '' ?> <?= $canAssign ? '' : 'disabled' ?>> Block this track
    </label>
    <label class="c3">Block note
      <input type="text" name="block_note" maxlength="500" value="<?= h($data['block_note']) ?>" <?= $canAssign ? '' : 'disabled' ?>>
    </label>

    <?php foreach (TAG_EDIT_CATS as $cat => $label): ?>
      <div class="<?= $cat === 'instrument' ? 'c6' : 'c3' ?>">
        <span class="hint"><?= h($label) ?></span>
        <div class="tagcell inline" data-cat="<?= h($cat) ?>" data-track="<?= (int)$id ?>">
          <?php foreach ($tagCurrent[$cat] ?? [] as $t): ?>
            <span class="tag <?= h($cat) ?>" data-id="<?= (int)$t['id'] ?>"><?= h((string)$t['name']) ?></span>
          <?php endforeach; ?>
          <?php if ($canTag): ?>
            <button type="button" class="addtag" title="Edit <?= h(strtolower($label)) ?> tags">＋</button>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>

    <label class="c6">Note
      <textarea name="note"><?= h($data['note']) ?></textarea>
    </label>
  </div>

  <div class="actions">
    <button type="submit" class="primary">Save</button>
    <?php if ($embed): ?>
      <button type="button" id="cancel">Close</button>
    <?php else: ?>
      <a class="btn" href="index.php">Back to list</a>
    <?php endif; ?>
  </div>
</form>

<?php if ($canTag): ?>
<div id="tagMenu" hidden>
  <input type="text" id="tagMenuInput" placeholder="Search or create new …" autocomplete="off">
  <div id="tagMenuList"></div>
  <div class="hint">Click toggles on/off · Enter creates a new tag · saved immediately</div>
</div>
<?php endif; ?>

<div id="toast"></div>

<script type="application/json" id="edit-config"><?= $jsConfig ?></script>
<script src="./edit.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>