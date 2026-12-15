<?php
/**
 * templates/playoff-week.php
 * Front-page Playoffs card: each bracket's games for the current playoff
 * week. $playoffWeek is rotc_playoff_week()'s return (includes/playoff-week.php);
 * the caller only includes this when it's non-null.
 */
$pwSide = function (array $s, string $helmSide): void {
    $src  = $s['fid'] !== '' ? rotc_helmet_src($s['fid'], $helmSide) : null;
    $flip = $s['fid'] !== '' && rotc_helmet_flip($s['fid'], $helmSide);
    $cls  = 'pw-team' . ($s['won'] === true ? ' is-won' : '') . ($s['won'] === false ? ' is-lost' : '');
    ?>
    <div class="<?= $cls ?>">
      <span class="pw-helm"><?php if ($src): ?><img src="<?= htmlspecialchars($src) ?>" alt=""<?= $flip ? ' class="flip"' : '' ?> loading="lazy"><?php endif; ?></span>
      <?php if ($s['seed'] !== null): ?><span class="pw-seed"><?= htmlspecialchars($s['seed']) ?></span><?php endif; ?>
      <span class="pw-name"><?= htmlspecialchars($s['name']) ?></span>
      <span class="pw-score"><?= $s['score'] !== null ? number_format($s['score'], 2) : '&ndash;' ?></span>
    </div>
    <?php
};
?>
<div class="card pw-card">
  <h2 class="card-title">Playoffs <span style="font-size:12px;font-weight:400;text-transform:none;color:var(--muted);">&mdash; Week <?= (int) $playoffWeek['week'] ?></span> <a href="<?= $base ?>/scores/playoff-brackets" style="font-size:12px;font-weight:400;text-transform:none;">Full brackets &rarr;</a></h2>
  <?php foreach ($playoffWeek['brackets'] as $br): ?>
    <section class="pw-bracket">
      <h3 class="pw-bracket-name"><?= htmlspecialchars($br['name']) ?><?php if ($br['title'] !== ''): ?> <span>for the <?= htmlspecialchars($br['title']) ?></span><?php endif; ?></h3>
      <div class="pw-games">
        <?php foreach ($br['games'] as $g): ?>
          <div class="pw-game">
            <?php $pwSide($g['sides'][0], 'right'); $pwSide($g['sides'][1], 'right'); ?>
            <div class="pw-status"><?= $g['final'] ? 'Final' : ($g['sides'][0]['score'] !== null ? 'Live' : 'Game ' . htmlspecialchars($g['id'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if ($br['byes']): ?>
        <p class="pw-byes">Bye: <?= implode(', ', array_map(fn($b) => '#' . htmlspecialchars($b['seed']) . ' ' . htmlspecialchars($b['name']), $br['byes'])) ?></p>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
</div>
