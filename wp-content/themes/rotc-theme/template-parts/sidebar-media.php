<?php
/**
 * template-parts/sidebar-media.php
 * Compact "Listen + Follow" sidebar card: the latest podcast episode with
 * a small play button, and the latest Instagram post as a thumbnail row.
 * Two short rows, kept small on purpose so the scores below stay
 * visible. Data comes from manage/api/wp-media.php (see
 * rotc_theme_get_media()). Each row hides itself when it has no data, and
 * the card renders nothing when both are empty.
 */
if (!defined('ABSPATH')) exit;

$rotc_media = rotc_theme_get_media();
$rotc_pod = $rotc_media['podcast'] ?? null;
$rotc_ig = $rotc_media['instagram'] ?? null;
if (!$rotc_pod && !$rotc_ig) return;
$rotc_ig_handle = $rotc_media['instagram_handle'] ?? 'returnofthechampions';
$rotc_ig_profile = $rotc_media['instagram_profile'] ?? 'https://www.instagram.com/returnofthechampions/';
?>
<div class="rotc-card rotc-media-card">
  <?php if ($rotc_pod): ?>
    <div class="rotc-media-row rotc-media-pod">
      <button type="button" class="rotc-media-thumb rotc-media-play" aria-label="<?php esc_attr_e('Play the latest episode', 'rotc-theme'); ?>">
        <img src="<?php echo esc_url($rotc_pod['cover']); ?>" alt="" width="48" height="48" loading="lazy">
        <span class="rotc-media-play-ico" aria-hidden="true"></span>
      </button>
      <a class="rotc-media-text" href="<?php echo esc_url($rotc_pod['page']); ?>">
        <span class="rotc-media-kicker"><?php echo esc_html('Podcast' . ($rotc_pod['number'] ? ' · Ep. ' . $rotc_pod['number'] : '') . ' · ' . $rotc_pod['duration']); ?></span>
        <span class="rotc-media-title"><?php echo esc_html($rotc_pod['title']); ?></span>
      </a>
      <audio preload="none" src="<?php echo esc_url($rotc_pod['audio']); ?>"></audio>
    </div>
  <?php endif; ?>
  <?php if ($rotc_ig): ?>
    <a class="rotc-media-row rotc-media-ig" href="<?php echo esc_url($rotc_ig['url']); ?>" target="_blank" rel="noopener">
      <span class="rotc-media-thumb"><img src="<?php echo esc_url($rotc_ig['image']); ?>" alt="" width="48" height="48" loading="lazy" referrerpolicy="no-referrer"></span>
      <span class="rotc-media-text">
        <span class="rotc-media-kicker">@<?php echo esc_html($rotc_ig_handle); ?></span>
        <span class="rotc-media-title"><?php echo esc_html($rotc_ig['caption'] !== '' ? $rotc_ig['caption'] : __('Latest post on Instagram', 'rotc-theme')); ?></span>
      </span>
    </a>
  <?php elseif ($rotc_pod): ?>
    <a class="rotc-media-follow" href="<?php echo esc_url($rotc_ig_profile); ?>" target="_blank" rel="noopener">@<?php echo esc_html($rotc_ig_handle); ?> on Instagram &rarr;</a>
  <?php endif; ?>
</div>
<?php if ($rotc_pod): ?>
<script>
(function () {
  var row = document.querySelector('.rotc-media-pod');
  if (!row) return;
  var btn = row.querySelector('.rotc-media-play'), a = row.querySelector('audio');
  btn.addEventListener('click', function () { a.paused ? a.play() : a.pause(); });
  a.addEventListener('play', function () { row.classList.add('is-playing'); btn.setAttribute('aria-label', 'Pause'); });
  ['pause', 'ended'].forEach(function (ev) {
    a.addEventListener(ev, function () { row.classList.remove('is-playing'); btn.setAttribute('aria-label', 'Play the latest episode'); });
  });
})();
</script>
<?php endif; ?>
