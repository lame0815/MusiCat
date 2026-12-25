<?php
declare(strict_types=1);

header('Content-Type: text/html; charset=UTF-8');
require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';

// Labels are English; the stored values (array keys) stay unchanged.
// Tags are staged in the page (add/remove) and applied to all selected entries on submit.
const TAG_EDIT_CATS = ['stil' => 'Style', 'mood' => 'Mood', 'szene' => 'Scene', 'setting' => 'Setting', 'instrument' => 'Instruments'];
const STATUS_OPTS  = ['neu' => 'New', 'getestet' => 'Tested', 'favorit' => 'Favorite', 'aussortiert' => 'Rejected'];
const VOCALS_OPTS  = ['instrumental' => 'Instrumental', 'chor' => 'Choir', 'gesang' => 'Vocals'];
const TYP_OPTS     = ['music' => 'Music', 'sfx' => 'SFX'];

auth_require('edit');

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

$pdo       = db();
$canAssign = auth_can('license_assign');
$canTag    = auth_can('tag');

$ids = array_values(array_unique(array_filter(
    array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))),
    fn($v) => $v > 0
)));
if (!$ids || count($ids) > 5000) {
    http_response_code(400);
    exit('No valid selection.');
}
$in = implode(',', array_fill(0, count($ids), '?'));
$st = $pdo->prepare("SELECT id, title, filename FROM tracks WHERE id IN ($in) ORDER BY id");
$st->execute($ids);
$existing = $st->fetchAll();
$ids = array_map('intval', array_column($existing, 'id'));
if (!$ids) {
    http_response_code(404);
    exit('Entries not found.');
}
$in = implode(',', array_fill(0, count($ids), '?'));

$tagList = array_fill_keys(array_keys(TAG_EDIT_CATS), []);
$tagCat  = [];
$tagsJs  = array_fill_keys(array_keys(TAG_EDIT_CATS), []);
foreach ($pdo->query('SELECT id, category, name FROM tags ORDER BY name') as $t) {
    if (isset($tagList[$t['category']])) {
        $tagList[$t['category']][] = $t;
        $tagCat[(int)$t['id']] = $t['category'];
        $tagsJs[$t['category']][] = ['id' => (int)$t['id'], 'name' => $t['name']];
    }
}

$licenseList = $pdo->query(
    'SELECT l.id, l.label, l.validity_status, o.name AS licensor
     FROM licenses l JOIN licensors o ON o.id = l.licensor_id
     ORDER BY l.id DESC'
)->fetchAll();
$licenseIds = array_map(static fn(array $l): int => (int)$l['id'], $licenseList);

function pick(string $key, array $allowed): ?string {
    $v = (string)($_POST[$key] ?? '');
    return in_array($v, $allowed, true) ? $v : null;
}

$errors = [];
$done = false;

if (($_POST['save'] ?? '') === '1') {
    if (!hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $errors[] = 'Invalid security token. Please reopen the dialog.';
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $set = [];
            $vals = [];

            $composer = trim((string)($_POST['composer'] ?? ''));
            if ($composer !== '') {
                $set[] = 'composer = ?';
                $vals[] = mb_substr($composer, 0, 255);
            }
            foreach (['rating', 'intensity'] as $f) {
                $v = (string)($_POST[$f] ?? '');
                if ($v === 'x') {
                    $set[] = "$f = NULL";
                } elseif (in_array($v, ['1', '2', '3', '4', '5'], true)) {
                    $set[] = "$f = ?";
                    $vals[] = (int)$v;
                }
            }
            foreach (['status' => STATUS_OPTS, 'vocals' => VOCALS_OPTS, 'typ' => TYP_OPTS] as $f => $allowed) {
                $v = pick($f, array_keys($allowed));
                if ($v !== null) {
                    $set[] = "$f = ?";
                    $vals[] = $v;
                }
            }
            $v = (string)($_POST['favorite'] ?? '');
            if ($v === '1' || $v === '0') {
                $set[] = 'favorite = ?';
                $vals[] = (int)$v;
            }
            $v = (string)($_POST['ai'] ?? '');
            if ($v === '1' || $v === '0') {
                $set[] = 'ai = ?';
                $vals[] = (int)$v;
            }

            // License assignment needs the license_assign permission
            if ($canAssign) {
                $v = (string)($_POST['license_id'] ?? '');
                if ($v === 'x') {
                    $set[] = 'license_id = NULL';
                } elseif (ctype_digit($v) && in_array((int)$v, $licenseIds, true)) {
                    $set[] = 'license_id = ?';
                    $vals[] = (int)$v;
                }
            }

            if ($set) {
                $pdo->prepare('UPDATE tracks SET ' . implode(', ', $set) . " WHERE id IN ($in)")
                    ->execute(array_merge($vals, $ids));
            }

            // Tag changes need the tag permission
            if ($canTag) {
                $insTag = $pdo->prepare('INSERT IGNORE INTO tags (category, name) VALUES (?, ?)');
                $getTag = $pdo->prepare('SELECT id FROM tags WHERE category = ? AND name = ?');
                $newTagId = function (string $cat, string $name) use ($insTag, $getTag): int {
                    $name = mb_substr(trim($name), 0, 100);
                    if ($name === '') {
                        return 0;
                    }
                    $insTag->execute([$cat, $name]);
                    $getTag->execute([$cat, $name]);
                    return (int)$getTag->fetchColumn();
                };

                $delTags = function (array $tagIds) use ($pdo, $ids, $in): void {
                    if (!$tagIds) {
                        return;
                    }
                    $tin = implode(',', array_fill(0, count($tagIds), '?'));
                    $pdo->prepare("DELETE FROM track_tags WHERE track_id IN ($in) AND tag_id IN ($tin)")
                        ->execute(array_merge($ids, $tagIds));
                };
                $insTT = $pdo->prepare('INSERT IGNORE INTO track_tags (track_id, tag_id) VALUES (?, ?)');
                $addTags = function (array $tagIds) use ($insTT, $ids): void {
                    foreach ($tagIds as $tid) {
                        foreach ($ids as $trackId) {
                            $insTT->execute([$trackId, $tid]);
                        }
                    }
                };

                foreach (array_keys(TAG_EDIT_CATS) as $cat) {
                    $remove = [];
                    foreach ((array)($_POST['remove'][$cat] ?? []) as $tid) {
                        $tid = (int)$tid;
                        if (($tagCat[$tid] ?? null) === $cat) {
                            $remove[$tid] = $tid;
                        }
                    }
                    $delTags(array_values($remove));

                    $add = [];
                    foreach ((array)($_POST['add'][$cat] ?? []) as $tid) {
                        $tid = (int)$tid;
                        if (($tagCat[$tid] ?? null) === $cat) {
                            $add[$tid] = $tid;
                        }
                    }
                    foreach (explode(',', (string)($_POST['new_tags'][$cat] ?? '')) as $name) {
                        $tid = $newTagId($cat, $name);
                        if ($tid > 0) {
                            $add[$tid] = $tid;
                        }
                    }
                    $addTags(array_values($add));
                }
            }

            $pdo->commit();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            $done = true;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Save failed: ' . $e->getMessage();
        }
    }
}

/** $map is value => label. */
function o(array $map): string {
    $out = '<option value="">– unchanged –</option>';
    foreach ($map as $value => $label) {
        $out .= '<option value="' . h((string)$value) . '">' . h((string)$label) . '</option>';
    }
    return $out;
}
$preview = array_slice($existing, 0, 4);

$jsConfig = json_encode(
    ['tags' => $tagsJs, 'done' => $done],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion = (int)@filemtime(__DIR__ . '/bulk.js');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Edit selection</title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<h2>Edit <?= count($ids) ?> entries</h2>
<div class="sub">
  <?= h(implode(' · ', array_map(fn($r) => $r['title'] ?: pathinfo((string)$r['filename'], PATHINFO_FILENAME), $preview))) ?>
  <?= count($existing) > count($preview) ? ' …' : '' ?>
  — Only filled-in fields are changed.
</div>

<?php foreach ($errors as $e): ?><div class="msg err"><?= h($e) ?></div><?php endforeach; ?>

<?php if ($done): ?>
  <div class="msg ok">Saved: <?= count($ids) ?> entries updated.</div>
<?php else: ?>
<form method="post" action="bulk.php" id="bulkForm">
  <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
  <input type="hidden" name="save" value="1">
  <input type="hidden" name="ids" value="<?= h(implode(',', $ids)) ?>">
  <div id="tagInputs"></div>

  <div class="grid">
    <?php if ($canTag): ?>
      <?php foreach (TAG_EDIT_CATS as $cat => $label): ?>
        <div class="<?= $cat === 'instrument' ? 'c6' : 'c3' ?>">
          <span class="hint"><?= h($label) ?> (+ add, − remove)</span>
          <div class="tagcell inline" data-cat="<?= h($cat) ?>">
            <button type="button" class="addtag" title="Edit <?= h(strtolower($label)) ?> tags">＋</button>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>

    <label>Type <select name="typ"><?= o(TYP_OPTS) ?></select></label>
    <label>Rating
      <select name="rating"><option value="">– unchanged –</option><option value="x">(clear)</option>
        <?php for ($i = 1; $i <= 5; $i++): ?><option value="<?= $i ?>"><?= $i ?></option><?php endfor; ?></select>
    </label>
    <label>Intensity
      <select name="intensity"><option value="">– unchanged –</option><option value="x">(clear)</option>
        <?php for ($i = 1; $i <= 5; $i++): ?><option value="<?= $i ?>"><?= $i ?></option><?php endfor; ?></select>
    </label>
    <label>Vocals <select name="vocals"><?= o(VOCALS_OPTS) ?></select></label>
    <label>Status <select name="status"><?= o(STATUS_OPTS) ?></select></label>

    <?php if ($canAssign): ?>
      <label class="c3">License
        <select name="license_id">
          <option value="">– unchanged –</option>
          <option value="x">(remove license)</option>
          <?php foreach ($licenseList as $l): ?>
            <?php
              $warn = in_array($l['validity_status'], LICENSE_WARN_STATUSES, true)
                  ? ' [' . (LICENSE_VALIDITY[$l['validity_status']] ?? $l['validity_status']) . ']'
                  : '';
            ?>
            <option value="<?= (int)$l['id'] ?>">#<?= (int)$l['id'] ?> – <?= h($l['label']) ?> (<?= h($l['licensor']) ?>)<?= h($warn) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php endif; ?>

    <label class="c3">Favorite
      <select name="favorite"><option value="">– unchanged –</option><option value="1">yes</option><option value="0">no</option></select>
    </label>
    <label class="c3">AI generated
      <select name="ai"><option value="">– unchanged –</option><option value="1">yes</option><option value="0">no</option></select>
    </label>
    <label class="c6">Composer (overwrites)
      <input type="text" name="composer" maxlength="255">
    </label>
  </div>

  <div class="actions">
    <button type="submit" class="primary">Apply to <?= count($ids) ?> entries</button>
    <button type="button" id="cancel">Close</button>
  </div>
</form>

<?php if ($canTag): ?>
<div id="tagMenu" hidden>
  <input type="text" id="tagMenuInput" placeholder="Search or create new …" autocomplete="off">
  <div id="tagMenuList"></div>
  <div class="hint">Click cycles: add → remove → off · Enter creates a new tag · applied on submit</div>
</div>
<?php endif; ?>
<?php endif; ?>

<script type="application/json" id="bulk-config"><?= $jsConfig ?></script>
<script src="./bulk.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>