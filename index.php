<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/api/setup_api.php';

if (setup_status() !== 'ok') {
    header('Location: setup.php');
    exit;
}

require __DIR__ . '/auth.php';
require __DIR__ . '/api/index_api.php';
auth_require('view');

$csrf = index_csrf();
$folderFilter = trim((string)($_GET['folder'] ?? ''));
$p    = index_params($_GET);
if (($_GET['export'] ?? '') === 'csv') {
    index_export_csv(db(), $p);
    exit;
}
$view = index_load(db(), $p);

$rows        = $view['rows'];
$tagsByTrack = $view['tagsByTrack'];
$tagOptions  = $view['tagOptions'];
$total       = $view['total'];
$pages       = $view['pages'];
$page        = $view['page'];
$sort        = $p['sort'];
$dir         = $p['dir'];
$grouped     = ($sort === 'folder');
$lastFolder  = null;

$canEdit     = auth_can('edit');
$canTag      = auth_can('tag');
$canLicAdmin = auth_can('license_manage');
$colCount    = $canEdit ? 11 : 10;
$playerVersion = (int)@filemtime(__DIR__ . '/player.js');

$jsConfig = json_encode(
    ['csrf' => $csrf, 'tags' => $view['tagsJs']],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion  = (int)@filemtime(__DIR__ . '/index.js');
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
require __DIR__ . '/head.php';
?>
<body>
<?php require __DIR__ . '/header.php'; ?>

<form class="filter" method="get" id="filterForm">
  <div class="main-filter">
    <label>Type
      <select name="typ" id="typFilter">
        <?php foreach (TYP_VALUES as $v => $label): ?>
          <option value="<?= h($v) ?>" <?= $p['typ'] === $v ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
        <option value="all" <?= $p['typ'] === 'all' ? 'selected' : '' ?>>All</option>
      </select>
    </label>
   
  </div>
  

  <div class="filter-fields">
    <label>Search
      <input type="search" name="q" value="<?= h($p['q']) ?>" placeholder="Title, Folder, Composer …">
    </label>
     
    <label>Loopable
      <select name="loopable"><?= triOptions($p['loopable']) ?></select>
    </label>
    <label>Vocals
      <select name="vocals"><?= triOptions($p['vocals']) ?></select>
    </label>
        <label>Composer
      <span class="pick">
        <input type="text" name="composer" value="<?= h($p['composer']) ?>">
        <button type="button" class="filter-btn" data-kind="composer" title="Browse composers" aria-label="Browse composers">▾</button>
      </span>
    </label>
    <label>Album
      <span class="pick">
        <input type="text" name="album" value="<?= h($p['album']) ?>">
        <button type="button" class="filter-btn" data-kind="album" title="Browse albums" aria-label="Browse albums">▾</button>
      </span>
    </label>

    <?php foreach (TAG_CATS as $cat => $label): ?>
      <label><?= h($label) ?>
        <select name="<?= h($cat) ?>">
          <option value="0">all</option>
          <?php foreach ($tagOptions[$cat] as $opt): ?>
            <option value="<?= (int)$opt['id'] ?>" <?= $p['tagSel'][$cat] === (int)$opt['id'] ? 'selected' : '' ?>><?= h($opt['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php endforeach; ?>

    <label>BPM from <input type="number" name="bpm_min" min="0" max="300" value="<?= $p['bpmMin'] ?? '' ?>"></label>
    <label>to <input type="number" name="bpm_max" min="0" max="300" value="<?= $p['bpmMax'] ?? '' ?>"></label>
    <label>Rating min
      <select name="rating_min">
        <option value="0">any</option>
        <?php for ($i = 1; $i <= 5; $i++): ?>
          <option value="<?= $i ?>" <?= $p['ratMin'] === $i ? 'selected' : '' ?>><?= $i ?>+</option>
        <?php endfor; ?>
      </select>
    </label>
    <label>License ID
      <input type="number" name="license" min="0" value="<?= $p['license'] > 0 ? (int)$p['license'] : '' ?>">
    </label>
    <label>License state
      <select name="lic_state">
        <option value="">any</option>
        <?php foreach (['none' => 'No license', 'valid' => 'Valid', 'expired' => 'Expired'] as $v => $label): ?>
          <option value="<?= h($v) ?>" <?= $p['licState'] === $v ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Validity
      <select name="validity">
        <option value="">any</option>
        <?php foreach (LICENSE_VALIDITY as $v => $label): ?>
          <option value="<?= h($v) ?>" <?= $p['validity'] === $v ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>AI generated
      <select name="ai">
        <option value="">any</option>
        <option value="only" <?= $p['ai'] === 'only' ? 'selected' : '' ?>>only AI</option>
        <option value="hide" <?= $p['ai'] === 'hide' ? 'selected' : '' ?>>hide AI</option>
      </select>
    </label>
    <label><span>Show blocked</span>
      <input type="checkbox" name="show_blocked" value="1" <?= $p['showBlocked'] ? 'checked' : '' ?>>
    </label>
    <label><span>Favorites</span>
      <input type="checkbox" name="fav" value="1" <?= $p['fav'] ? 'checked' : '' ?>>
    </label>
        <input type="hidden" name="folder" id="folderInput" value="<?= h($folderFilter) ?>">
    <?php if ($folderFilter !== ''): ?>
      <span class="muted">Folder: <?= h($folderFilter) ?>
        <a href="?<?= h(http_build_query(array_diff_key($_GET, ['folder' => 1, 'page' => 1]))) ?>" title="Remove folder filter">×</a>
      </span>
    <?php endif; ?>

    <?php if ($sort !== 'folder'): ?>
      <input type="hidden" name="sort" value="<?= h($sort) ?>">
      <input type="hidden" name="dir" value="<?= $dir === 'DESC' ? 'desc' : 'asc' ?>">
    <?php endif; ?>

    <button type="submit">Search</button>
    <a href="index.php">Reset</a>
            <button type="button" class="icon-btn filter-btn" data-kind="folder"
            title="Browse folders" aria-label="Browse folders"><?= icon('folder') ?></button>

    
  </div>
</form>

<div class="bulkbar">
  <?php if ($canEdit): ?>
    <button type="button" id="bulkBtn" class="primary" disabled>Edit selection (<span id="selCount">0</span>)</button>
    <button type="button" id="groupBtn" disabled>Group …</button>
    <button type="button" id="selClear" disabled>Clear selection</button>
  <?php endif; ?>
  <?php if (auth_can('export_permission')): ?>
    <a class="btn" href="?<?= h(http_build_query(array_merge(array_diff_key($_GET, ['page' => 1]), ['export' => 'csv']))) ?>">Export CSV</a>
  <?php endif; ?>
  <span class="muted"><?= $total ?> results<?= $canEdit ? ' · The selection is kept across pages' : '' ?></span>
  <?= pagerHtml($page, $pages) ?>
</div>

<table>
  <thead>
    <tr>
      <?php if ($canEdit): ?>
        <th class="chk"><input type="checkbox" id="selPage" title="Select all on this page"></th>
      <?php endif; ?>
      <th><?= sortLink('folder', 'Folder', $sort, $dir) ?> / <?= sortLink('title', 'Title', $sort, $dir) ?></th>
      <th>Style</th>
      <th>Mood</th>
      <th><?= sortLink('bpm', 'BPM', $sort, $dir) ?></th>
      <th><?= sortLink('intensity', 'Int.', $sort, $dir) ?></th>
      <th><?= sortLink('duration', 'Duration', $sort, $dir) ?></th>
      <th><?= sortLink('rating', 'Rating', $sort, $dir) ?></th>
      <th>Cover</th>
      <th>Preview</th>
      <th></th>
    </tr>
  </thead>
  <tbody>
  <?php if (!$rows): ?>
    <tr><td colspan="<?= $colCount ?>">No results.</td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <?php if ($grouped && $r['folder'] !== $lastFolder): $lastFolder = $r['folder']; ?>
      <tr class="group"><td colspan="<?= $colCount ?>">
        <div class="group-head">
          <?php if ($canEdit): ?>
            <input type="checkbox" class="groupsel" data-folder="<?= h((string)$r['folder']) ?>"
                   title="Select all tracks in this folder" aria-label="Select all tracks in this folder">
          <?php endif; ?>
          <span><?= folderLabel((string)$r['folder'], true) ?></span>
        </div>
      </td></tr>
    <?php endif; ?>
    <?php
      $thumb = thumbUrl($r['content_hash'] ?? null);
      $info  = license_info($r);
      $chips = metaChips($r, $tagsByTrack[$r['id']] ?? []);
      $tg    = $tagsByTrack[$r['id']] ?? [];
    ?>
    <tr data-id="<?= (int)$r['id'] ?>" data-folder="<?= h((string)$r['folder']) ?>"<?= $info['hidden'] ? ' class="blocked"' : '' ?>>
      <?php if ($canEdit): ?>
        <td class="chk"><input type="checkbox" class="rowsel" value="<?= (int)$r['id'] ?>"></td>
      <?php endif; ?>
      <td>
        <?php if ($canEdit): ?>
          <button type="button" class="fav-btn<?= $r['favorite'] ? ' on' : '' ?>" data-id="<?= (int)$r['id'] ?>"
                  aria-pressed="<?= $r['favorite'] ? 'true' : 'false' ?>" title="Toggle favorite"><?= $r['favorite'] ? '♥' : '♡' ?></button>
        <?php else: ?>
          <span class="fav-static"><?= $r['favorite'] ? '♥' : '♡' ?></span>
        <?php endif; ?>
        <?= trackIcons($r) ?><strong><a class="black_link" href="view.php?id=<?= (int)$r['id'] ?>"><?= h($r['title'] ?: pathinfo((string)$r['filename'], PATHINFO_FILENAME)) ?></a></strong>
        <?php if ($r['composer']): ?><span class="muted"> · <?= h((string)$r['composer']) ?></span><?php endif; ?>
        <?php if ($r['album']): ?><span class="muted album"> · <?= h((string)$r['album']) ?></span><?php endif; ?>
        <?php if (!$grouped): ?><div><?= folderLabel((string)$r['folder']) ?></div><?php endif; ?>
        <?php if ($chips !== ''): ?><div class="meta-chips"><?= $chips ?></div><?php endif; ?>
        <?php if ($canTag || !empty($tg['szene']) || !empty($tg['setting'])): ?>
          <div class="extra-tags">
            <?= tagInline((int)$r['id'], 'szene', $tg['szene'] ?? []) ?>
            <?= tagInline((int)$r['id'], 'setting', $tg['setting'] ?? []) ?>
          </div>
        <?php endif; ?>
      </td>
      <?= tagCell((int)$r['id'], 'stil', $tg['stil'] ?? []) ?>
      <?= tagCell((int)$r['id'], 'mood', $tg['mood'] ?? []) ?>
      <td><?= $r['bpm'] ?? '–' ?><div class="muted"><?= h((string)$r['musical_key']) ?></div></td>
      <td><?= $r['intensity'] ?? '–' ?></td>
      <td><?= fmtDuration($r['duration_sec']) ?></td>
      <?= starCell((int)$r['id'], $r['rating'] !== null ? (int)$r['rating'] : null) ?>
      <td><img src="<?= h($thumb ?? 'nocover.png') ?>" width="96" height="96" loading="lazy" alt=""></td>
      <td><audio controls preload="none" src="stream.php?id=<?= (int)$r['id'] ?>"></audio></td>
      <td class="actions">
        <?= downloadLink((int)$r['id'], $info['no_download'] && !$canLicAdmin) ?>
        <?php if ($canEdit): ?>
          <a class="icon-btn edit-btn" href="edit.php?id=<?= (int)$r['id'] ?>" title="Edit" aria-label="Edit"><?= icon('pencil') ?></a>
          <?php if ((int)$r['child_count'] > 0): ?>
            <button type="button" class="icon-btn btn-ungroup"
                    data-id="<?= (int)$r['id'] ?>"
                    data-children="<?= (int)$r['child_count'] ?>"
                    title="Ungroup" aria-label="Ungroup"><?= icon('unlink') ?></button>
          <?php endif; ?>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?= pagerHtml($page, $pages) ?>

<?php if ($canTag): ?>
<div id="tagMenu" hidden>
  <input type="text" id="tagMenuInput" placeholder="Search or create new …" autocomplete="off">
  <div id="tagMenuList"></div>
  <div class="hint">Click toggles on/off · Enter creates a new tag</div>
</div>
<?php endif; ?>

<?php if ($canEdit): ?>
<dialog id="editDialog">
  <iframe id="editFrame" name="editFrame" title="Edit entry" src="about:blank"></iframe>
</dialog>
<dialog id="bulkDialog">
  <iframe id="bulkFrame" name="bulkFrame" title="Edit selection" src="about:blank"></iframe>
</dialog>
<dialog id="groupDialog">
  <h3>Group tracks</h3>
  <p class="muted">Choose the main track. All other selected tracks will be placed under it.</p>
  <div id="groupList"></div>
  <div id="groupMsg"></div>
  <div class="gbtns">
    <button type="button" id="groupCancel">Cancel</button>
    <button type="button" id="groupOk" class="primary" disabled>OK</button>
  </div>
</dialog>
<?php endif; ?>

<dialog id="filterDialog" class="filter-dialog">
  <h3 id="filterTitle"></h3>
  <input type="search" id="filterSearch" placeholder="Search …" autocomplete="off">
  <div id="filterList"></div>
  <div class="actions"><button type="button" id="filterClose">Close</button></div>
</dialog>
<div id="toast"></div>

<script type="application/json" id="index-config"><?= $jsConfig ?></script>
<script src="./player.js?v=<?= $playerVersion ?>" defer></script>
<script src="./index.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>