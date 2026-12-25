<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/productions_api.php';
require __DIR__ . '/api/index_api.php';

auth_require('view');

$db      = db();
$csrf    = prod_csrf();
$canEdit = auth_can('production_edit');

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    header('Location: productions.php');
    exit;
}

$prod   = prod_get($db, $id);
$usages = $prod ? prod_usages($db, $prod) : [];
if (!$prod) {
    http_response_code(404);
}

$backParam = back_url('');
$backUrl   = $backParam !== '' ? $backParam : 'productions.php';
$backLabel = $backParam !== '' ? 'Back' : 'All productions';

$jsConfig = json_encode(
    [
        'csrf'         => $csrf,
        'productionId' => $prod ? (int)$prod['id'] : 0,
        'usages'       => $usages,
        'canEdit'      => $canEdit,
    ],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion  = (int)@filemtime(__DIR__ . '/productions_list.js');
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
require __DIR__ . '/head.php';
?>
<body>
<?php require __DIR__ . '/header.php'; ?>

<?php if (!$prod): ?>

  <p><a href="<?= h($backUrl) ?>">&larr; <?= h($backLabel) ?></a></p>
  <p>Production not found.</p>

<?php else: ?>

  <div class="page-head">
    <h2><?= h((string)$prod['title']) ?></h2>
    <div class="head-actions">
      <a class="btn" href="<?= h($backUrl) ?>">&larr; <?= h($backLabel) ?></a>
      <?php if ($canEdit): ?>
        <button type="button" class="btn prod-edit" data-id="<?= (int)$prod['id'] ?>">Edit</button>
      <?php endif; ?>
    </div>
  </div>

  <p class="muted">
    <?= $prod['customer'] ? 'Customer: ' . h((string)$prod['customer']) . ' · ' : '' ?>
    <?= $prod['production_date'] ? 'Produced: ' . h((string)$prod['production_date']) . ' · ' : '' ?>
    <?= $prod['release_date'] ? 'Released: ' . h((string)$prod['release_date']) : '' ?>
  </p>
  <?php if ($prod['notes']): ?><p><?= h((string)$prod['notes']) ?></p><?php endif; ?>

  <h3>Used tracks</h3>

  <?php if ($canEdit): ?>
    <p><button type="button" id="importBtn">Import DaVinci Resolve EDL with audio</button></p>

    <dialog id="importDialog">
      <h3>Import DaVinci Resolve EDL with audio</h3>
      <p class="muted">In DaVinci Resolve, export the timeline as “EDL with audio”.</p>
      <form id="importForm">
        <label>File (.edl)
          <input type="file" name="file" accept=".edl,.txt" required>
        </label>
        <label>Frame rate
          <select name="fps">
            <?php foreach (['23.976', '24', '25', '29.97', '30', '50', '59.94', '60'] as $fr): ?>
              <option value="<?= $fr ?>" <?= (float)$fr === (float)PRODUCTION_IMPORT_FPS ? 'selected' : '' ?>><?= $fr ?> fps</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Timeline start
          <input type="text" name="offset" value="<?= h(PRODUCTION_IMPORT_START) ?>" placeholder="HH:MM:SS:FF" maxlength="12">
        </label>
        <label>Only audio tracks
          <input type="text" name="tracks" placeholder="e.g. A3, A4 (empty = all audio tracks)" maxlength="60">
        </label>
        <label><span>Skip video and image clips</span>
          <input type="checkbox" name="skip_video" value="1" checked>
        </label>
        <label><span>Merge adjacent segments of the same clip</span>
          <input type="checkbox" name="merge" value="1" checked>
        </label>
        <button type="submit" class="primary">Import</button>
        <button type="button" id="importCancel">Cancel</button>
      </form>
    </dialog>

    <form id="usageForm" class="filter">
      <div class="filter-fields">
        <label>Track from library
          <input type="search" id="trackSearch" placeholder="Search title, filename or hash …" autocomplete="off">
        </label>
        <div id="trackResults" hidden></div>
        <input type="hidden" name="track_id" value="0">
        <label>or other music
          <input type="text" name="title" maxlength="255" placeholder="Title of external music">
        </label>
        <label>Start
          <input type="text" name="time_in" placeholder="HH:MM:SS" pattern="\d{1,3}:[0-5]\d:[0-5]\d" maxlength="9">
        </label>
        <label>End
          <input type="text" name="time_out" placeholder="HH:MM:SS" pattern="\d{1,3}:[0-5]\d:[0-5]\d" maxlength="9">
        </label>
        <label>Note
          <input type="text" name="note" maxlength="500">
        </label>
        <button type="submit" class="primary">Add</button>
      </div>
      <div id="usageSelected"></div>
    </form>

    <dialog id="prodDialog">
      <iframe id="prodFrame" title="Edit production" src="about:blank"></iframe>
    </dialog>
    <dialog id="externalDialog">
      <h3>Delete external titles</h3>
      <p><span id="externalCount">0</span> titles will be removed from this production:</p>
      <ul id="externalList"></ul>
      <div class="actions">
        <button type="button" id="externalOk" class="primary">Delete all</button>
        <button type="button" id="externalCancel">Cancel</button>
    </div>
    </dialog>
  <?php endif; ?>
  <?php if ($canEdit): ?>
    <p><button type="button" id="externalDeleteBtn" disabled>Delete external titles</button></p>
  <?php endif; ?>
  <table id="usageTable">
    <thead>
      <tr>
        <th>Title</th>
        <th>Start</th>
        <th>End</th>
        <th>Duration</th>
        <th>Note</th>
        <th>Warnings</th>
        <th></th>
      </tr>
    </thead>
    <tbody id="usageBody"></tbody>
  </table>

<?php endif; ?>

<div id="toast"></div>

<script type="application/json" id="productions-config"><?= $jsConfig ?></script>
<script src="./productions_list.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>
