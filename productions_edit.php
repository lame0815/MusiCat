<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/productions_api.php';

auth_require('production_edit');

$db        = db();
$id        = (int)($_GET['id'] ?? 0);
$embed     = isset($_GET['embed']);
$canDelete = auth_can('production_delete');

$prod = null;
if ($id > 0) {
    $prod = prod_get($db, $id);
    if (!$prod) {
        http_response_code(404);
        exit('Production not found.');
    }
}

$jsConfig = json_encode(
    ['csrf' => prod_csrf(), 'id' => $prod ? (int)$prod['id'] : 0, 'embed' => $embed],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion = (int)@filemtime(__DIR__ . '/productions_edit.js');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $prod ? 'Edit production' : 'New production' ?></title>
<link rel="stylesheet" href="style.css">
</head>
<body>
<h2><?= $prod ? 'Edit production' : 'New production' ?></h2>

<form id="prodForm" class="filter">
  <input type="hidden" name="id" value="<?= $prod ? (int)$prod['id'] : 0 ?>">
  <div class="filter-fields">
    <label>Title
      <input type="text" name="title" required maxlength="255" value="<?= h((string)($prod['title'] ?? '')) ?>">
    </label>
    <label>Customer
      <input type="text" name="customer" maxlength="255" value="<?= h((string)($prod['customer'] ?? '')) ?>">
    </label>
    <label>Production date
      <input type="date" name="production_date" value="<?= h((string)($prod['production_date'] ?? '')) ?>">
    </label>
    <label>Release date
      <input type="date" name="release_date" value="<?= h((string)($prod['release_date'] ?? '')) ?>">
    </label>
    <label>Notes
      <input type="text" name="notes" value="<?= h((string)($prod['notes'] ?? '')) ?>">
    </label>
  </div>

  <div class="actions">
    <button type="submit" class="primary"><?= $prod ? 'Save' : 'Create' ?></button>
    <?php if ($embed): ?>
      <button type="button" id="prodCancel">Close</button>
    <?php else: ?>
      <a class="btn" href="productions_list.php<?= $prod ? '?id=' . (int)$prod['id'] : '' ?>">Back</a>
    <?php endif; ?>
    <?php if ($prod && $canDelete): ?>
      <button type="button" id="prodDelete">Delete production</button>
    <?php endif; ?>
  </div>
</form>

<div id="toast"></div>

<script type="application/json" id="prodedit-config"><?= $jsConfig ?></script>
<script src="./productions_edit.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>
