<?php
/**
 * podcast/index.php -- every ROTC Podcast episode with a player, served
 * as /podcast/ (root index.php routes it here). Episodes come from
 * includes/podcast.php.
 */
require_once __DIR__ . '/../includes/podcast.php';
$page_title = 'The Buckley Championship Hour — Return of the Champions';
$current_tab = '';
include __DIR__ . '/../templates/header.php';
$pod = rotc_podcast_data();
$show = $pod['show'];
?>
<link rel="alternate" type="application/rss+xml" title="<?= htmlspecialchars($show['title'] ?? 'The ROTC Podcast') ?>" href="<?= htmlspecialchars(rotc_podcast_feed_url()) ?>">
<div class="rotc-pod-page">
  <div class="card rotc-pod">
    <div class="rotc-pod-row rotc-pod-hero">
      <img class="rotc-pod-cover" src="<?= $base ?>/podcast/cover.jpg" alt="The ROTC Podcast cover" width="160" height="160">
      <div class="rotc-pod-body">
        <h1 class="card-title" style="padding-left:0"><?= htmlspecialchars($show['title'] ?? 'The ROTC Podcast') ?></h1>
        <p class="rotc-pod-sum"><?= htmlspecialchars($show['description'] ?? '') ?></p>
        <div class="rotc-pod-subs">
          <a href="<?= htmlspecialchars(rotc_podcast_feed_url()) ?>" class="rotc-pod-sub">RSS feed</a>
          <button type="button" class="rotc-pod-sub" onclick="navigator.clipboard&&navigator.clipboard.writeText('<?= rotc_podcast_feed_url() ?>').then(()=>{this.textContent='Copied!'})">Copy feed link</button>
        </div>
        <p class="rotc-pod-meta">To subscribe, paste the feed link into your podcast app (Apple Podcasts: Library, then Follow a Show by URL).</p>
      </div>
    </div>
  </div>

  <?php if (!$pod['episodes']): ?>
    <div class="card"><p class="rotc-pod-sum" style="padding-top:12px">The first episode is on the way.</p></div>
  <?php endif; ?>
  <?php foreach ($pod['episodes'] as $ep): ?>
    <div class="card rotc-pod" id="<?= htmlspecialchars($ep['slug']) ?>">
      <div class="rotc-pod-body" style="padding-top:12px">
        <div class="rotc-pod-meta"><?php if (!empty($ep['number'])): ?>Episode <?= (int)$ep['number'] ?> &middot; <?php endif; ?><?= htmlspecialchars(rotc_podcast_date($ep)) ?> &middot; <?= rotc_podcast_hms((int)$ep['duration']) ?></div>
        <div class="rotc-pod-title"><?= htmlspecialchars($ep['title']) ?></div>
        <?php if (!empty($ep['summary'])): ?><p class="rotc-pod-sum"><?= htmlspecialchars($ep['summary']) ?></p><?php endif; ?>
      </div>
      <audio class="rotc-pod-audio" controls preload="none" src="<?= htmlspecialchars(rotc_podcast_audio_url($ep)) ?>"></audio>
    </div>
  <?php endforeach; ?>
</div>
<?php include __DIR__ . '/../templates/footer.php'; ?>
