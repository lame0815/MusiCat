<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api/index_api.php';   // also loads inc/license.php

auth_require('license_details');

$pdo       = db();
$canManage = auth_can('license_manage');
$csrf      = license_csrf_token();

$licensors = $pdo->query(
    'SELECT o.*, (SELECT COUNT(*) FROM licenses l WHERE l.licensor_id = o.id) AS license_count
     FROM licensors o ORDER BY o.name'
)->fetchAll();

$licenses = $pdo->query(
    'SELECT l.id, l.label, l.kind, l.valid_until, l.validity_status, o.name AS licensor_name,
            (SELECT COUNT(*) FROM tracks t WHERE t.license_id = l.id) AS track_count
     FROM licenses l JOIN licensors o ON o.id = l.licensor_id
     ORDER BY l.id DESC'
)->fetchAll();

$editLicense = $editLicensor = null;
if ($canManage) {
    $q = (string)($_GET['license'] ?? '');
    if ($q === 'new') {
        $editLicense = ['id' => 0, 'kind' => 'purchase', 'validity_status' => 'unknown', 'links' => []];
    } elseif (ctype_digit($q)) {
        $editLicense = license_load($pdo, (int)$q);
    }
    $q = (string)($_GET['licensor'] ?? '');
    if ($q === 'new') {
        $editLicensor = ['id' => 0];
    } elseif (ctype_digit($q)) {
        $st = $pdo->prepare('SELECT * FROM licensors WHERE id = ?');
        $st->execute([(int)$q]);
        $editLicensor = $st->fetch() ?: null;
    }
}

function opts(array $map, string $selected): string
{
    $out = '';
    foreach ($map as $key => $label) {
        $out .= '<option value="' . h((string)$key) . '"' . ((string)$key === $selected ? ' selected' : '') . '>'
              . h((string)$label) . '</option>';
    }
    return $out;
}
$val = static fn(?array $row, string $k): string => h((string)($row[$k] ?? ''));
require __DIR__ . '/head.php';
require __DIR__ . '/header.php';
?>

<body>
<!-- Use the navigation of your other pages here -->
<h1>Licenses</h1>
  <p><a  class="btn primary"  href="<?= h(back_url('settings.php')) ?>">&larr; Back</a></p>

<?php if (!empty($_GET['ok'])): ?><div class="notice"><?= h((string)$_GET['ok']) ?></div><?php endif; ?>
<?php if (!empty($_GET['err'])): ?><div class="notice blocked"><?= h((string)$_GET['err']) ?></div><?php endif; ?>

<?php if ($editLicense): ?>
  <h2><?= $editLicense['id'] ? 'Edit license #' . (int)$editLicense['id'] : 'New license' ?></h2>
  <form method="post" action="api/licenses_api.php" class="form-grid">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="save_license">
    <input type="hidden" name="id" value="<?= (int)$editLicense['id'] ?>">
    <label>Licensor
      <select name="licensor_id" required>
        <option value="">–</option>
        <?php foreach ($licensors as $o): ?>
          <option value="<?= (int)$o['id'] ?>" <?= (int)($editLicense['licensor_id'] ?? 0) === (int)$o['id'] ? 'selected' : '' ?>><?= h($o['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Label <input name="label" maxlength="190" required value="<?= $val($editLicense, 'label') ?>"></label>
    <label>Kind <select name="kind"><?= opts(LICENSE_KINDS, (string)$editLicense['kind']) ?></select></label>
    <label>Reference <input name="reference" maxlength="190" value="<?= $val($editLicense, 'reference') ?>"></label>
    <label>Tier <input name="tier" maxlength="100" value="<?= $val($editLicense, 'tier') ?>"></label>
    <label>Purchased on <input type="date" name="purchased_on" value="<?= $val($editLicense, 'purchased_on') ?>"></label>
    <label>Valid from <input type="date" name="valid_from" value="<?= $val($editLicense, 'valid_from') ?>"></label>
    <label>Valid until <input type="date" name="valid_until" value="<?= $val($editLicense, 'valid_until') ?>"></label>
    <label>SPDX ID <input name="spdx_id" maxlength="100" value="<?= $val($editLicense, 'spdx_id') ?>"></label>
    <label>Attribution text <input name="attribution_text" maxlength="500" value="<?= $val($editLicense, 'attribution_text') ?>"></label>
    <label>Restrictions <textarea name="restrictions" rows="3"><?= $val($editLicense, 'restrictions') ?></textarea></label>
    <label>Legal approved on <input type="date" name="legal_approved_on" value="<?= $val($editLicense, 'legal_approved_on') ?>"></label>
    <label>Legal approved by <input name="legal_approved_by" maxlength="190" value="<?= $val($editLicense, 'legal_approved_by') ?>"></label>
    <label>Validity <select name="validity_status"><?= opts(LICENSE_VALIDITY, (string)$editLicense['validity_status']) ?></select></label>
    <label>Warning text <input name="validity_note" maxlength="500" value="<?= $val($editLicense, 'validity_note') ?>"></label>
    <label>Note <textarea name="note" rows="2"><?= $val($editLicense, 'note') ?></textarea></label>
    <p><button type="submit">Save</button> <a href="licenses.php">Cancel</a></p>
  </form>

  <?php if ($editLicense['id']): ?>
    <h3>Documents</h3>
    <table>
      <?php foreach ($editLicense['links'] as $lk): ?>
        <tr>
          <td><?= h(LICENSE_DOC_TYPES[$lk['doc_type']] ?? $lk['doc_type']) ?></td>
          <td>
            <?php if (license_valid_link((string)$lk['url'])): ?>
              <a href="<?= h((string)$lk['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($lk['label']) ?></a>
            <?php else: ?><?= h($lk['label']) ?> (invalid link)<?php endif; ?>
          </td>
          <td><?= h((string)$lk['note']) ?></td>
          <td><?= h((string)$lk['last_checked_on']) ?></td>
          <td>
            <form method="post" action="api/licenses_api.php" data-confirm="Delete this link?">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <input type="hidden" name="action" value="delete_link">
              <input type="hidden" name="id" value="<?= (int)$lk['id'] ?>">
              <button type="submit">Delete</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
    <form method="post" action="api/licenses_api.php" class="form-grid">
      <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
      <input type="hidden" name="action" value="add_link">
      <input type="hidden" name="license_id" value="<?= (int)$editLicense['id'] ?>">
      <label>URL <input type="url" name="url" maxlength="2048" required></label>
      <label>Label <input name="label" maxlength="190" required></label>
      <label>Type <select name="doc_type"><?= opts(LICENSE_DOC_TYPES, 'other') ?></select></label>
      <label>Note <input name="note" maxlength="255"></label>
      <label>Last checked <input type="date" name="last_checked_on"></label>
      <p><button type="submit">Add link</button></p>
    </form>
  <?php endif; ?>
<?php endif; ?>

<?php if ($editLicensor): ?>
  <h2><?= $editLicensor['id'] ? 'Edit licensor' : 'New licensor' ?></h2>
  <form method="post" action="api/licenses_api.php" class="form-grid">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <input type="hidden" name="action" value="save_licensor">
    <input type="hidden" name="id" value="<?= (int)$editLicensor['id'] ?>">
    <label>Name <input name="name" maxlength="190" required value="<?= $val($editLicensor, 'name') ?>"></label>
    <label>Website <input type="url" name="website" maxlength="2048" value="<?= $val($editLicensor, 'website') ?>"></label>
    <label>Account URL <input type="url" name="account_url" maxlength="2048" value="<?= $val($editLicensor, 'account_url') ?>"></label>
    <label>Contact <input name="contact" maxlength="255" value="<?= $val($editLicensor, 'contact') ?>"></label>
    <label>Note <textarea name="note" rows="2"><?= $val($editLicensor, 'note') ?></textarea></label>
    <p><button type="submit">Save</button> <a href="licenses.php">Cancel</a></p>
  </form>
<?php endif; ?>

<h2>Licenses <?php if ($canManage): ?><a href="?license=new">+ New</a><?php endif; ?></h2>
<table>
  <tr><th>ID</th><th>Label</th><th>Licensor</th><th>Kind</th><th>Valid until</th><th>Validity</th><th>Tracks</th><?= $canManage ? '<th></th>' : '' ?></tr>
  <?php foreach ($licenses as $l): ?>
    <tr>
      <td><code><?= (int)$l['id'] ?></code></td>
      <td><?= h($l['label']) ?></td>
      <td><?= h($l['licensor_name']) ?></td>
      <td><?= h(LICENSE_KINDS[$l['kind']] ?? $l['kind']) ?></td>
      <td><?= h((string)$l['valid_until']) ?: '–' ?></td>
      <td><?= h(LICENSE_VALIDITY[$l['validity_status']] ?? $l['validity_status']) ?></td>
      <td><a href="index.php?license=<?= (int)$l['id'] ?>&amp;show_blocked=1"><?= (int)$l['track_count'] ?></a></td>
      <?php if ($canManage): ?>
        <td>
          <a href="?license=<?= (int)$l['id'] ?>">Edit</a>
          <form method="post" action="api/licenses_api.php" data-confirm="Delete license #<?= (int)$l['id'] ?>?" style="display:inline">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="delete_license">
            <input type="hidden" name="id" value="<?= (int)$l['id'] ?>">
            <button type="submit">Delete</button>
          </form>
        </td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
</table>

<h2>Licensors <?php if ($canManage): ?><a href="?licensor=new">+ New</a><?php endif; ?></h2>
<table>
  <tr><th>Name</th><th>Website</th><th>Account</th><th>Licenses</th><?= $canManage ? '<th></th>' : '' ?></tr>
  <?php foreach ($licensors as $o): ?>
    <tr>
      <td><?= h($o['name']) ?></td>
      <td><?php if ($o['website']): ?><a href="<?= h($o['website']) ?>" target="_blank" rel="noopener noreferrer">Website</a><?php endif; ?></td>
      <td><?php if ($o['account_url']): ?><a href="<?= h($o['account_url']) ?>" target="_blank" rel="noopener noreferrer">Account</a><?php endif; ?></td>
      <td><?= (int)$o['license_count'] ?></td>
      <?php if ($canManage): ?>
        <td>
          <a href="?licensor=<?= (int)$o['id'] ?>">Edit</a>
          <form method="post" action="api/licenses_api.php" data-confirm="Delete licensor '<?= h($o['name']) ?>'?" style="display:inline">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="delete_licensor">
            <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
            <button type="submit">Delete</button>
          </form>
        </td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
</table>
</body>
</html>