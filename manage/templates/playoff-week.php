<?php
/**
 * templates/playoff-week.php
 * Front-page Playoffs card: the ROTC Championship as a mirrored
 * March-Madness bracket (left half -> trophy + final <- right half),
 * then the Toilet Bowl game with its urinal cake. Teams are shown by
 * helmet (full name on hover), not by name or abbreviation.
 * $playoffWeek is rotc_playoff_week()'s return (includes/playoff-week.php);
 * the caller only includes this when it's non-null.
 */
$pwHelm = function (array $s, string $face): string {
    $src = $s['fid'] !== '' ? rotc_helmet_src($s['fid'], $face) : null;
    if (!$src) return '<span class="pb-helm pb-tbd" title="' . htmlspecialchars($s['from'] ? 'Winner of Game ' . $s['from'] : 'TBD') . '">?</span>';
    $flip = rotc_helmet_flip($s['fid'], $face) ? ' class="flip"' : '';
    return '<span class="pb-helm"><img src="' . htmlspecialchars($src) . '" alt="' . htmlspecialchars($s['name']) . '"' . $flip . ' loading="lazy"></span>';
};
// $face: which SIDE of the layout the team sits on, as rotc_helmet_src()
// means it (a 'left' helmet faces right, toward the middle). Passing the
// bracket half's own side makes every helmet face the trophy.
$pwGame = function (array $g, string $face, string $extra = '') use ($pwHelm): void { ?>
  <div class="pb-game<?= $extra ?>">
    <?php foreach ($g['sides'] as $s):
      $cls = 'pb-team' . ($s['won'] === true ? ' is-won' : '') . ($s['won'] === false ? ' is-lost' : ''); ?>
      <div class="<?= $cls ?>" title="<?= htmlspecialchars($s['fid'] !== '' ? $s['name'] : ($s['from'] ? 'Winner of Game ' . $s['from'] : 'TBD')) ?>">
        <span class="pb-seed"><?= $s['seed'] !== null ? (int) $s['seed'] : '' ?></span>
        <?= $pwHelm($s, $face) ?>
        <span class="pb-score"><?= $s['score'] !== null ? number_format($s['score'], 2) : '' ?></span>
      </div>
    <?php endforeach; ?>
    <?php if ($g['live']): ?><span class="pb-flag is-live">Live</span><?php elseif ($g['final']): ?><span class="pb-flag">Final</span><?php endif; ?>
  </div>
<?php };
$pwHalf = function (array $cols, string $side) use ($pwGame): void {
    // $cols arrive outside-in; the right half renders inside-out.
    $n = count($cols);
    foreach ($cols as $i => $col) $cols[$i] = ['col' => $col, 'leaf' => $i === 0 && $n > 1];
    if ($side === 'right') $cols = array_reverse($cols);
    foreach ($cols as $c): $col = $c['col']; ?>
      <div class="pb-col<?= $c['leaf'] ? ' is-leaf' : '' ?>">
        <?php foreach ($col as $group): ?>
          <div class="pb-group<?= count($group) > 1 ? ' is-pair' : '' ?>">
            <?php foreach ($group as $g): ?>
              <div class="pb-slot"><?php $pwGame($g, $side); ?></div>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endforeach;
};
$champ = $playoffWeek['champ'];
$toilet = $playoffWeek['toilet'];
?>
<div class="card pw-card">
  <h2 class="card-title">Playoffs <span style="font-size:12px;font-weight:400;text-transform:none;color:var(--muted);">&mdash; Week <?= (int) $playoffWeek['week'] ?></span> <a href="<?= $base ?>/scores/playoff-brackets" style="font-size:12px;font-weight:400;text-transform:none;">Full brackets &rarr;</a></h2>

  <?php if ($champ): ?>
    <h3 class="pw-bracket-name"><?= htmlspecialchars($champ['name']) ?></h3>
    <div class="pb-scroll">
      <div class="pb-bracket">
        <div class="pb-half pb-left"><?php $pwHalf($champ['left'], 'left'); ?></div>
        <div class="pb-center">
          <div class="pb-trophy">
            <img src="<?= $base ?>/assets/img/rotc-trophy.png" alt="The ROTC trophy">
          </div>
          <div class="pb-final-label">Championship &middot; Wk <?= (int) $champ['final']['week'] ?></div>
          <div class="pb-slot pb-final"><?php $pwGame($champ['final'], 'right', ' is-final'); ?></div>
          <div class="pb-champion">
            <?php if ($champ['champion']): ?>
              <?= htmlspecialchars($champ['champion']['name']) ?> &mdash; <?= htmlspecialchars($champ['title'] ?: 'Champion') ?>
            <?php else: ?>
              <?= htmlspecialchars($champ['title'] ?: 'ROTC Champion') ?>
            <?php endif; ?>
          </div>
        </div>
        <div class="pb-half pb-right"><?php $pwHalf($champ['right'], 'right'); ?></div>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($toilet): ?>
    <div class="pw-toilet">
      <svg class="pw-cake" viewBox="0 0 120 120" role="img" aria-label="Urinal cake">
        <defs>
          <radialGradient id="pwCakeG" cx="40%" cy="35%" r="70%">
            <stop offset="0" stop-color="#FFD3E6"/><stop offset=".6" stop-color="#F48FBF"/><stop offset="1" stop-color="#D9649E"/>
          </radialGradient>
        </defs>
        <ellipse cx="60" cy="68" rx="52" ry="40" fill="#C2558B"/>
        <ellipse cx="60" cy="60" rx="52" ry="40" fill="url(#pwCakeG)"/>
        <?php
        // The little grid of holes (offset every other row), kept inside the top ellipse.
        for ($row = 0; $row < 6; $row++):
          $y = 33 + $row * 11;
          for ($col = 0; $col < 9; $col++):
            $x = 12 + $col * 12 + ($row % 2 ? 6 : 0);
            $dx = ($x - 60) / 46; $dy = ($y - 60) / 33;
            if ($dx * $dx + $dy * $dy > 1) continue; ?>
          <circle cx="<?= $x ?>" cy="<?= $y ?>" r="2.6" fill="#B84A80" opacity=".75"/>
        <?php endfor; endfor; ?>
        <ellipse cx="42" cy="42" rx="14" ry="6" fill="#fff" opacity=".35" transform="rotate(-20 42 42)"/>
      </svg>
      <div class="pw-toilet-body">
        <h3 class="pw-bracket-name"><?= htmlspecialchars($toilet['name']) ?><?php if ($toilet['title'] !== ''): ?> <span>for the <?= htmlspecialchars($toilet['title']) ?></span><?php endif; ?></h3>
        <div class="pw-toilet-games">
          <?php foreach ($toilet['games'] as $g) $pwGame($g, 'left', ' is-toilet'); ?>
        </div>
      </div>
    </div>
  <?php endif; ?>
</div>
