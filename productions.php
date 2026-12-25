<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/productions_api.php';
require __DIR__ . '/api/index_api.php';

auth_require('view');

// Old links (productions.php?id=…) go to the track list of the production
$legacyId = (int)($_GET['id'] ?? 0);
if ($legacyId > 0) {
    $q = ['id' => $legacyId];
    if (isset($_GET['back'])) {
        $q['back'] = (string)$_GET['back'];
    }
    header('Location: productions_list.php?' . http_build_query($q));
    exit;
}

$db          = db();
$csrf        = prod_csrf();
$canEdit     = auth_can('production_edit');
$canDelete   = auth_can('production_delete');
$canSettings = auth_can('edit');

// Date filters (year, 'none' or empty)
$pdFilter = prod_filter_param($_GET['pd'] ?? '');
$rdFilter = prod_filter_param($_GET['rd'] ?? '');
$filtered = ($pdFilter !== '' || $rdFilter !== '');

$list  = prod_list($db, ['pd' => $pdFilter, 'rd' => $rdFilter]);
$years = ['pd' => prod_years($db, 'production_date'), 'rd' => prod_years($db, 'release_date')];

$yearOptions = static function (array $ys, string $cur): string {
    $out = '<option value="">any</option><option value="none"' . ($cur === 'none' ? ' selected' : '') . '>no date</option>';
    foreach ($ys as $y) {
        $out .= '<option value="' . h($y) . '"' . ($cur === $y ? ' selected' : '') . '>' . h($y) . '</option>';
    }
    return $out;
};

$jsConfig = json_encode(
    ['csrf' => $csrf],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion  = (int)@filemtime(__DIR__ . '/productions.js');
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
require __DIR__ . '/head.php';
?>
<body>
<?php require __DIR__ . '/header.php'; ?>

    <h1>Productions</h2>
       
      <?php if ($canSettings): ?>
        <a class="btn primary" href="settings.php">&larr; Settings</a>
      <?php endif; ?>
      <?php if ($canEdit): ?>
        <button type="button" class="btn primary prod-edit" data-id="0" title="New production" aria-label="New production">+</button>
      <?php endif; ?>
 <h2>All Productions</h2>


  <form method="get" action="productions.php" class="filter">
    <div class="filter-fields">
      <label>Production date
        <select name="pd"><?= $yearOptions($years['pd'], $pdFilter) ?></select>
      </label>
      <label>Release date
        <select name="rd"><?= $yearOptions($years['rd'], $rdFilter) ?></select>
      </label>
      <button type="submit">Filter</button>
      <?php if ($filtered): ?><a href="productions.php">Reset</a><?php endif; ?>
    </div>
  </form>

  <table>
    <thead>
      <tr>
        <th>Title</th>
        <th>Customer</th>
        <th>Production date</th>
        <th>Release date</th>
        <th>Tracks</th>
        <?php if ($canDelete): ?><th></th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
    <?php if (!$list): ?>
      <tr><td colspan="<?= $canDelete ? 6 : 5 ?>"><?= $filtered ? 'No productions match the filter.' : 'No productions yet.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($list as $r): ?>
      <tr>
        <td><strong><a class="black_link" href="productions_list.php?id=<?= (int)$r['id'] ?>"><?= h((string)$r['title']) ?></a></strong></td>
        <td><?= h((string)$r['customer']) ?></td>
        <td><?= h((string)$r['production_date']) ?></td>
        <td><?= h((string)$r['release_date']) ?></td>
        <td><?= (int)$r['usage_count'] ?></td>
        <?php if ($canDelete): ?>
          <td class="actions">
            <button type="button" class="btn-del-prod" data-id="<?= (int)$r['id'] ?>">Delete</button>
          </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <?php if ($canEdit): ?>
    <dialog id="prodDialog">
      <iframe id="prodFrame" title="Edit production" src="about:blank"></iframe>
    </dialog>
  <?php endif; ?>

<div id="toast"></div>

<script type="application/json" id="productions-config"><?= $jsConfig ?></script>
<script src="./productions.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>