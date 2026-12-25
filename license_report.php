<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/api/license_report_api.php';

auth_require('license_details');

$rows      = license_report_rows(db());
$warnCount = count(array_filter($rows, static fn(array $r): bool => $r['warnings'] !== []));

$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
require __DIR__ . '/head.php';
?>
<body>
<?php require __DIR__ . '/header.php'; ?>

<h1>License Report</h1>

<a class="btn primary" href="settings.php">&larr; Settings</a>


<div class="page-head">
  <h2>Track Overview</h2>
  <div class="head-actions">
    <span class="muted"><?= count($rows) ?> tracks used in productions · <?= $warnCount ?> with warnings</span>
  </div>
</div>

<table>
  <thead>
    <tr>
      <th>Title</th>
      <th>Productions</th>
      <th>Used in</th>
      <th>License</th>
      <th>Licensor</th>
      <th>License warnings</th>
    </tr>
  </thead>
  <tbody>
  <?php if (!$rows): ?>
    <tr><td colspan="6">No tracks are used in productions yet.</td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td>
        <strong><a class="black_link" href="view.php?id=<?= (int)$r['id'] ?>&amp;back=license_report.php"><?= h($r['title']) ?></a></strong>
      </td>
      <td><?= (int)$r['count'] ?></td>
      <td>
        <?php foreach ($r['productions'] as $i => $p): ?>
          <?= $i > 0 ? ', ' : '' ?><a href="productions_list.php?id=<?= (int)$p['id'] ?>&amp;back=license_report.php"><?= h($p['title']) ?></a>
        <?php endforeach; ?>
      </td>
      <td>
        <?php if ($r['license_id'] !== null): ?>
          <a href="licenses.php?id=<?= (int)$r['license_id'] ?>;back=license_report.php">#<?= (int)$r['license_id'] ?><?= $r['license'] !== '' ? ' – ' . h($r['license']) : '' ?></a>
        <?php else: ?>
          <span class="muted">–</span>
        <?php endif; ?>
      </td>
      <td>
        <?php if ($r['license_id'] !== null && $r['licensor'] !== ''): ?>
          <a href="licenses.php?id=<?= (int)$r['license_id'] ?>;back=license_report.php"><?= h($r['licensor']) ?></a>
        <?php else: ?>
          <span class="muted">–</span>
        <?php endif; ?>
      </td>
      <td>
        <?php foreach ($r['warnings'] as $w): ?>
          <span class="wchip w-<?= h($w['level']) ?>"><?= h($w['text']) ?></span>
        <?php endforeach; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

</body>
</html>
