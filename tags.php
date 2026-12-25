<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/tags_api.php';

auth_require('edit');

$pdo   = db();
$cats  = tags_categories($pdo);
$state = tags_state($_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET, $cats);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    tags_handle_post($pdo, $cats);
    $q = tags_query($state);
    header('Location: tags.php' . ($q !== '' ? '?' . $q : ''));
    exit;
}

$flash    = tags_take_flash();
$tags     = tags_list($pdo, $state);
$csrf     = tags_csrf();
$jsConfig = json_encode(
    ['all' => tags_all_by_cat($pdo)],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion = (int)@filemtime(__DIR__ . '/tags.js');

/** Hidden fields that keep the current filter after an action. */
function tags_state_fields(array $state): string
{
    $out = '';
    foreach ($state as $k => $v) {
        $out .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    return $out;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Manage tags</title>
<link rel="stylesheet" href="style.css?v=<?= (int)@filemtime(__DIR__ . '/style.css') ?>">
</head>
<body>

<?php $siteTitle = 'Music Database'; require __DIR__ . '/header.php'; ?>

<h1>Manage tags</h1>
<p><a class="btn primary" href="settings.php">← Settings</a></p>

<?php if ($flash): ?>
  <div class="msg <?= h($flash[0]) ?>"><?= h($flash[1]) ?></div>
<?php endif; ?>

<div class="card">
  <form method="post" class="row">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="add">
    <?= tags_state_fields($state) ?>
    <label>Category
      <select name="category">
        <?php foreach ($cats as $key => $label): ?>
          <option value="<?= h($key) ?>" <?= $state['cat'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>New tag
      <input type="text" name="name" maxlength="<?= TAG_NAME_MAX ?>" required placeholder="Name">
    </label>
    <button type="submit" class="primary">Add</button>
  </form>
</div>

<div class="card">
  <form method="get" class="row">
    <label>Category
      <select name="cat">
        <option value="">all</option>
        <?php foreach ($cats as $key => $label): ?>
          <option value="<?= h($key) ?>" <?= $state['cat'] === $key ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Search
      <input type="search" name="q" value="<?= h($state['q']) ?>" placeholder="Name contains …">
    </label>
    <input type="hidden" name="sort" value="<?= h($state['sort']) ?>">
    <input type="hidden" name="dir" value="<?= h($state['dir']) ?>">
    <button type="submit">Filter</button>
    <a class="btn" href="tags.php">Reset</a>
    <a class="btn" href="index.php">To list</a>
    <span class="muted"><?= count($tags) ?> tags</span>
  </form>
</div>

<table>
  <thead>
    <tr>
      <th><?= tags_sort_link($state, 'cat', 'Category') ?></th>
      <th><?= tags_sort_link($state, 'name', 'Name') ?></th>
      <th class="num"><?= tags_sort_link($state, 'count', 'Tracks') ?></th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php if (!$tags): ?>
    <tr><td colspan="4">No tags found.</td></tr>
  <?php endif; ?>
  <?php foreach ($tags as $t): ?>
    <?php
      $missingCnt = (int)$t['total_cnt'] - (int)$t['active_cnt'];
      $catLabel   = $cats[$t['category']] ?? $t['category'];
    ?>
    <tr>
      <td><span class="badge <?= h($t['category']) ?>"><?= h($catLabel) ?></span></td>
      <td><?= h($t['name']) ?></td>
      <td class="num">
        <?php if (isset(TAG_CATS[$t['category']]) && (int)$t['active_cnt'] > 0): ?>
          <a href="index.php?<?= h(http_build_query([$t['category'] => (int)$t['id']])) ?>" title="Show tracks in the list"><?= (int)$t['active_cnt'] ?></a>
        <?php else: ?>
          <?= (int)$t['active_cnt'] ?>
        <?php endif; ?>
        <?php if ($missingCnt > 0): ?><span class="muted" title="Assignments to entries whose file is missing">(+<?= $missingCnt ?> missing)</span><?php endif; ?>
      </td>
      <td class="actions">
        <button type="button" class="small js-rename"
                data-id="<?= (int)$t['id'] ?>" data-name="<?= h($t['name']) ?>" data-cat="<?= h($catLabel) ?>">Rename</button>
        <button type="button" class="small js-merge"
                data-id="<?= (int)$t['id'] ?>" data-name="<?= h($t['name']) ?>" data-cat="<?= h($catLabel) ?>"
                data-catkey="<?= h($t['category']) ?>" data-count="<?= (int)$t['total_cnt'] ?>">Merge</button>
        <button type="button" class="small danger js-delete"
                data-id="<?= (int)$t['id'] ?>" data-name="<?= h($t['name']) ?>" data-cat="<?= h($catLabel) ?>"
                data-count="<?= (int)$t['total_cnt'] ?>">Delete</button>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<dialog id="renameDialog">
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="rename">
    <input type="hidden" name="id" id="renameId">
    <?= tags_state_fields($state) ?>
    <h3>Rename tag</h3>
    <p class="muted" id="renameInfo"></p>
    <input type="text" name="name" id="renameName" maxlength="<?= TAG_NAME_MAX ?>" required>
    <div class="btns">
      <button type="button" class="js-close">Cancel</button>
      <button type="submit" class="primary">Rename</button>
    </div>
  </form>
</dialog>

<dialog id="mergeDialog">
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="merge">
    <input type="hidden" name="id" id="mergeId">
    <?= tags_state_fields($state) ?>
    <h3>Merge tags</h3>
    <p id="mergeText"></p>
    <label>Merge into (this tag is kept)
      <select name="target" id="mergeTarget" required></select>
    </label>
    <p class="muted" id="mergeHint"></p>
    <div class="btns">
      <button type="button" class="js-close">Cancel</button>
      <button type="submit" class="primary" id="mergeSubmit">Merge</button>
    </div>
  </form>
</dialog>

<dialog id="deleteDialog">
  <form method="post">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="delete">
    <input type="hidden" name="id" id="deleteId">
    <?= tags_state_fields($state) ?>
    <h3>Delete tag?</h3>
    <p id="deleteText"></p>
    <div class="btns">
      <button type="button" class="js-close">Cancel</button>
      <button type="submit" class="danger">Yes, delete</button>
    </div>
  </form>
</dialog>

<script type="application/json" id="tags-config"><?= $jsConfig ?></script>
<script src="./tags.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>