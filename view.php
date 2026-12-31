<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/api/view_api.php';
require_once __DIR__ . '/api/similar_api.php';
require_once __DIR__ . '/api/productions_api.php';

auth_require('view');

$csrf = index_csrf();
$id   = (int)($_GET['id'] ?? 0);
$view = view_load(db(), $id);

$usedIn = [];
try {
    $usedIn = prod_for_track(db(), $id);
} catch (Throwable $e) {
    // The productions tables may not exist yet; the page works without them.
    error_log('prod_for_track: ' . $e->getMessage());
}

if ($view === null) {
    http_response_code(404);
    exit('Entry not found.');
}

$m        = $view['main'];
$parent   = $view['parent'];
$children = $view['children'];
$album    = $view['album'];
$playerVersion = (int)@filemtime(__DIR__ . '/player.js');
$tags     = $view['tags'];
$missing  = ((int)$m['missing'] === 1);
$cover    = thumbUrl($m['content_hash'] ?? null) ?? 'nocover.png';
$title    = displayTitle($m);
$subParts = array_filter([trim((string)($m['composer'] ?? '')), trim((string)($m['album'] ?? ''))], fn($s) => $s !== '');

$jsConfig = json_encode(
    ['csrf' => $csrf, 'durationSec' => $m['duration_sec'] !== null ? (float)$m['duration_sec'] : null],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$jsVersion  = (int)@filemtime(__DIR__ . '/view.js');
$cssVersion = (int)@filemtime(__DIR__ . '/style.css');
$navUrl = static fn(?int $tid): ?string => $tid ? 'view.php?id=' . $tid . '&autoplay=1' : null;
$similar = similar_find(db(), (int)$m['id']);
$lic    = license_track_info(db(), (int)$m['id']);
$licRow = ($lic['id'] > 0 && auth_can('license_details')) ? license_load(db(), $lic['id']) : null;
require __DIR__ . '/head.php';
?>
<body class="page-track">
<?php require __DIR__ . '/header.php'; ?>

  <p><a  class="btn primary"  href="<?= h(back_url('index.php')) ?>">&larr; Back</a></p>

<nav class="crumbs">
  <?php if ($parent): ?>
    <span class="muted">Parent Tracks:
      <a  class="btn primary"  href="view.php?id=<?= (int)$parent['id'] ?>"><?= h(displayTitle($parent)) ?></a>
    </span>
  <?php endif; ?>
</nav>

<section class="player" data-id="<?= (int)$m['id'] ?>"
         data-prev="<?= (int)($view['prev'] ?? 0) ?>" data-next="<?= (int)($view['next'] ?? 0) ?>">
  <div class="cover"><img src="<?= h($cover) ?>" alt="Cover"></div>

  <div class="info">
    <div class="eyebrow">
      <?php if (!empty($m['typ'])): ?><span class="badge"><?= h((string)$m['typ']) ?></span><?php endif; ?>
      <?php if ($m['parentId'] !== null): ?><span class="badge child">↳ Child</span><?php endif; ?>
      <?php if ($missing): ?><span class="badge warn">File missing</span><?php endif; ?>
    </div>
    <?= trackIcons($m) ?><h2 class="track-title"><?= $m['favorite'] ? '♥ ' : '' ?><?= h($title) ?></h2>
    <?php if ($subParts): ?><div class="track-sub"><?= h(implode(' · ', $subParts)) ?></div><?php endif; ?>
    <?= licenseNotice($lic) ?>

    <?php if (!$missing): ?>
      <div class="controls">
        <?php $prevUrl = $navUrl($view['prev']); $nextUrl = $navUrl($view['next']); ?>
        <?php if ($prevUrl): ?><a class="ctl" href="<?= h($prevUrl) ?>" title="Previous Title"><?= player_icon('prev') ?></a>
        <?php else: ?><span class="ctl disabled"><?= player_icon('prev') ?></span><?php endif; ?>

        <button type="button" class="ctl btn-play" id="playBtn" title="Play / Pause"><?= player_icon('play') ?><?= player_icon('pause') ?></button>

        <?php if ($nextUrl): ?><a class="ctl" href="<?= h($nextUrl) ?>" title="Next Title"><?= player_icon('next') ?></a>
        <?php else: ?><span class="ctl disabled"><?= player_icon('next') ?></span><?php endif; ?>

        <span class="time" id="tCur">0:00</span>
        <input type="range" id="seek" min="0" max="1000" value="0" aria-label="Position">
        <span class="time" id="tDur"><?= fmtDuration($m['duration_sec']) ?></span>
      </div>
      <audio id="audio" preload="metadata" src="stream.php?id=<?= (int)$m['id'] ?>"></audio>
    <?php endif; ?>

    <div class="rating-line">
      <?= view_stars((int)$m['id'], $m['rating'] !== null ? (int)$m['rating'] : null) ?>
      <?php if (auth_can('edit')): ?>
      <button type="button" class="edit-btn" data-id="<?= (int)$m['id'] ?>"><?= icon('pencil') ?> Edit</button>
      <?php endif; ?>
      <?php if (!$missing && (!$lic['no_download'] || auth_can('license_manage'))): ?>
        <a class="dl-btn" href="download.php?id=<?= (int)$m['id'] ?>"><?= icon('download') ?> Download</a>
      <?php endif; ?>
    </div>

    <?php $details = view_details($m); ?>
    <?php if ($details): ?>
      <dl class="details">
        <?php foreach ($details as [$label, $html]): ?>
          <div><dt><?= h($label) ?></dt><dd><?= $html ?></dd></div>
        <?php endforeach; ?>
      </dl>
    <?php endif; ?>

    <?php $chips = view_tag_chips($tags[$m['id']] ?? []); ?>
    <?php if ($chips !== ''): ?><div class="track-tags"><?= $chips ?></div><?php endif; ?>
  </div>
</section>

<?php if ($licRow): ?>
<h3 class="section-title">License #<?= (int)$licRow['id'] ?></h3>
<dl class="details">
  <div><dt>Label</dt><dd><?= h($licRow['label']) ?></dd></div>
  <div><dt>Licensor</dt><dd><?= h($licRow['licensor_name']) ?></dd></div>
  <div><dt>Kind</dt><dd><?= h(LICENSE_KINDS[$licRow['kind']] ?? $licRow['kind']) ?></dd></div>
  <div><dt>Tier</dt><dd><?= h((string)$licRow['tier']) ?: '–' ?></dd></div>
  <div><dt>Reference</dt><dd><?= h((string)$licRow['reference']) ?: '–' ?></dd></div>
  <div><dt>Valid until</dt><dd><?= h((string)$licRow['valid_until']) ?: 'no expiry' ?></dd></div>
  <div><dt>Validity</dt><dd><?= h(LICENSE_VALIDITY[$licRow['validity_status']] ?? $licRow['validity_status']) ?></dd></div>
  <div><dt>Legal approval</dt><dd><?= $licRow['legal_approved_on'] ? h((string)$licRow['legal_approved_on'] . ' – ' . (string)$licRow['legal_approved_by']) : '–' ?></dd></div>
  <?php if ($licRow['attribution_text']): ?><div><dt>Attribution</dt><dd><?= h((string)$licRow['attribution_text']) ?></dd></div><?php endif; ?>
  <?php if ($licRow['restrictions']): ?><div><dt>Restrictions</dt><dd style="white-space:pre-wrap"><?= h((string)$licRow['restrictions']) ?></dd></div><?php endif; ?>
  <?php if ($licRow['links']): ?>
    <div><dt>Documents</dt><dd>
      <?php foreach ($licRow['links'] as $lk): ?>
        <?php if (license_valid_link((string)$lk['url'])): ?>
          <div><a href="<?= h((string)$lk['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h((string)$lk['label']) ?></a>
            <span class="muted">(<?= h(LICENSE_DOC_TYPES[$lk['doc_type']] ?? $lk['doc_type']) ?>)</span></div>
        <?php endif; ?>
      <?php endforeach; ?>
    </dd></div>
  <?php endif; ?>
</dl>
<?php endif; ?>

<h3 class="section-title">Child Tracks (<?= count($children) ?>)</h3>
<?php if (!$children): ?>
  <p class="muted">No Child Tracks.</p>
<?php else: ?>
<div class="wrap">
  <table>
    <thead>
      <tr>
        <th>Folder / Title</th><th>Genre</th><th>Mood</th><th>BPM</th><th>Int.</th>
        <th>Duration</th><th>Rating</th><th>Preview</th><th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($children as $r): ?>
      <tr class="clickable" data-href="view.php?id=<?= (int)$r['id'] ?>">
        <td>
          <?= $r['favorite'] ? '♥ ' : '' ?><strong><a class="black_link" href="view.php?id=<?= (int)$r['id'] ?>"><?= h(displayTitle($r)) ?></a></strong>
          <?php if ($r['composer']): ?><span class="muted"> · <?= h((string)$r['composer']) ?></span><?php endif; ?>
          <div><?= folderLabel((string)$r['folder']) ?></div>
        </td>
        <?= view_tag_cell('stil', $tags[$r['id']]['stil'] ?? []) ?>
        <?= view_tag_cell('mood', $tags[$r['id']]['mood'] ?? []) ?>
        <td><?= $r['bpm'] ?? '–' ?><div class="muted"><?= h((string)$r['musical_key']) ?></div></td>
        <td><?= $r['intensity'] ?? '–' ?></td>
        <td><?= fmtDuration($r['duration_sec']) ?></td>
        <?= starCell((int)$r['id'], $r['rating'] !== null ? (int)$r['rating'] : null) ?>
        <td><audio controls preload="none" src="stream.php?id=<?= (int)$r['id'] ?>"></audio></td>
        <td class="actions">
          <?= downloadLink((int)$r['id']) ?>
          <?php if (auth_can('edit')): ?>
          <button type="button" class="icon-btn edit-btn" data-id="<?= (int)$r['id'] ?>" title="Edit" aria-label="Edit"><?= icon('pencil') ?></button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if (trim((string)($m['album'] ?? '')) !== ''): ?>
<h3 class="section-title">Album: <?= h((string)$m['album']) ?> (<?= count($album) ?>)</h3>
<div class="wrap">
  <table>
    <thead>
      <tr>
        <th>Nr.</th><th>Title</th><th>Genre</th><th>Mood</th><th>BPM</th><th>Duration</th><th>Rating</th><th>Preview</th><th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($album as $r): $isCur = ((int)$r['id'] === $id); ?>
      <tr class="clickable<?= $isCur ? ' current' : '' ?>" data-href="view.php?id=<?= (int)$r['id'] ?>">
        <td><?= $r['track_number'] ?? '–' ?></td>
        <td>
          <?= $r['favorite'] ? '♥ ' : '' ?><strong><a class="black_link" href="view.php?id=<?= (int)$r['id'] ?>"><?= h(displayTitle($r)) ?></a></strong>
          <?php if ($isCur): ?><span class="badge">playing</span><?php endif; ?>
          <?php if ($r['composer']): ?><span class="muted"> · <?= h((string)$r['composer']) ?></span><?php endif; ?>
        </td>
        <?= view_tag_cell('stil', $tags[$r['id']]['stil'] ?? []) ?>
        <?= view_tag_cell('mood', $tags[$r['id']]['mood'] ?? []) ?>
        <td><?= $r['bpm'] ?? '–' ?><div class="muted"><?= h((string)$r['musical_key']) ?></div></td>
        <td><?= fmtDuration($r['duration_sec']) ?></td>
        <?= starCell((int)$r['id'], $r['rating'] !== null ? (int)$r['rating'] : null) ?>
        <td><audio controls preload="none" src="stream.php?id=<?= (int)$r['id'] ?>"></audio></td>
        <td class="actions">
          <?= downloadLink((int)$r['id']) ?>
          <?php if (auth_can('edit')): ?>
          <button type="button" class="icon-btn edit-btn" data-id="<?= (int)$r['id'] ?>" title="Edit" aria-label="Edit"><?= icon('pencil') ?></button>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($similar): ?>
<h3 class="section-title" id="similar">Similar tracks</h3>
<div class="wrap">
  <table>
    <thead>
      <tr><th>Match</th><th>Title</th><th>BPM / Key</th><th>Duration</th><th>Preview</th></tr>
    </thead>
    <tbody>
    <?php foreach ($similar as $s): ?>
      <tr>
        <td title="<?= h(similar_hint($s['parts'])) ?>"><strong><?= (int)$s['score'] ?>%</strong></td>
        <td>
          <a class="black_link" href="view.php?id=<?= (int)$s['id'] ?>"><?= h($s['title'] ?: pathinfo((string)$s['filename'], PATHINFO_FILENAME)) ?></a>
          <div><?= folderLabel((string)$s['folder']) ?></div>
        </td>
        <td><?= $s['bpm'] ?? '–' ?><div class="muted"><?= h((string)$s['musical_key']) ?></div></td>
        <td><?= fmtDuration($s['duration_sec']) ?></td>
        <td><audio controls preload="none" src="stream.php?id=<?= (int)$s['id'] ?>"></audio></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h3>Used in productions</h3>
<?php if (!$usedIn): ?>
  <p class="muted">Not used in any production yet.</p>
<?php else: ?>
  <table>
    <thead>
      <tr>
        <th>Production</th>
        <th>Customer</th>
        <th>Production date</th>
        <th>Release date</th>
        <th>Start</th>
        <th>End</th>
        <th>Note</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($usedIn as $u): ?>
      <tr>
        <td><a href="productions.php?id=<?= (int)$u['id'] ?>&amp;back=<?= rawurlencode('view.php?id=' . (int)$id) ?>"><?= h((string)$u['title']) ?></a></td>
        <td><?= h((string)$u['customer']) ?></td>
        <td><?= h((string)$u['production_date']) ?></td>
        <td><?= h((string)$u['release_date']) ?></td>
        <td><?= h((string)$u['time_in']) ?></td>
        <td><?= h((string)$u['time_out']) ?></td>
        <td><?= h((string)$u['note']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>

<dialog id="editDialog">
  <iframe id="editFrame" title="Edit entry" src="about:blank"></iframe>
</dialog>

<div id="toast"></div>

<script type="application/json" id="view-config"><?= $jsConfig ?></script>
<script src="player.js?v=<?= $playerVersion ?>" defer></script>
<script src="view.js?v=<?= $jsVersion ?>" defer></script>
</body>
</html>