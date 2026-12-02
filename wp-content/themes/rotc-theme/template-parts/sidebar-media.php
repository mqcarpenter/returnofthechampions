<?php
/**
 * template-parts/sidebar-media.php
 * Sidebar card with two clearly labeled blocks:
 *  - "The ROTC Podcast": a promo for the show itself (cover, name, a
 *    one-line pitch, play-latest, and a link to all episodes and
 *    subscribing), not just one episode.
 *  - "On Instagram": the league's social feed (latest post thumbnail and
 *    caption, plus a Follow link).
 * Data comes from manage/api/wp-media.php (rotc_theme_get_media()). Each
 * block hides itself when it has no data, and the card renders nothing
 * when both are empty.
 */
if (!defined('ABSPATH')) exit;

$rotc_media = rotc_theme_get_media();
$rotc_pod = $rotc_media['podcast'] ?? null;
$rotc_ig = $rotc_media['instagram'] ?? null;
$rotc_ig_handle = $rotc_media['instagram_handle'] ?? 'returnofthechampions';
$rotc_ig_profile = $rotc_media['instagram_profile'] ?? 'https://www.instagram.com/returnofthechampions/';
if (!$rotc_pod && !$rotc_ig && !$rotc_media) return;
?>
<div class="rotc-card rotc-media-card">
  <?php if ($rotc_pod): ?>
    <section class="rotc-media-block rotc-media-pod" aria-label="<?php esc_attr_e('The ROTC Podcast', 'rotc-theme'); ?>">
      <div class="rotc-media-label"><span class="rotc-media-ico rotc-media-ico-mic" aria-hidden="true"></span><?php esc_html_e('The ROTC Podcast', 'rotc-theme'); ?></div>
      <div class="rotc-media-body">
        <button type="button" class="rotc-media-thumb rotc-media-play" aria-label="<?php esc_attr_e('Play the latest episode', 'rotc-theme'); ?>">
          <img src="<?php echo esc_url($rotc_pod['cover']); ?>" alt="" width="72" height="72" loading="lazy">
          <span class="rotc-media-play-ico" aria-hidden="true"></span>
        </button>
        <div class="rotc-media-text">
          <a class="rotc-media-name" href="<?php echo esc_url($rotc_pod['page']); ?>"><?php echo esc_html($rotc_pod['show']); ?></a>
          <span class="rotc-media-desc"><?php esc_html_e('Max and Liz talk the league every week.', 'rotc-theme'); ?></span>
          <span class="rotc-media-latest"><?php echo esc_html(($rotc_pod['number'] ? 'Latest: Ep. ' . $rotc_pod['number'] : 'Latest') . ' · ' . $rotc_pod['duration']); ?></span>
        </div>
      </div>
      <a class="rotc-media-cta" href="<?php echo esc_url($rotc_pod['page']); ?>"><?php esc_html_e('All episodes &amp; subscribe', 'rotc-theme'); ?> &rarr;</a>
      <audio preload="none" src="<?php echo esc_url($rotc_pod['audio']); ?>"></audio>
    </section>
  <?php endif; ?>
  <section class="rotc-media-block rotc-media-ig" aria-label="<?php esc_attr_e('Instagram', 'rotc-theme'); ?>">
    <div class="rotc-media-label"><span class="rotc-media-ico rotc-media-ico-ig" aria-hidden="true"></span><?php esc_html_e('On Instagram', 'rotc-theme'); ?></div>
    <?php if ($rotc_ig): ?>
      <a class="rotc-media-body" href="<?php echo esc_url($rotc_ig['url']); ?>" target="_blank" rel="noopener">
        <span class="rotc-media-thumb"><img src="<?php echo esc_url($rotc_ig['image']); ?>" alt="" width="72" height="72" loading="lazy" referrerpolicy="no-referrer"></span>
        <span class="rotc-media-text">
          <span class="rotc-media-name">@<?php echo esc_html($rotc_ig_handle); ?></span>
          <span class="rotc-media-desc"><?php echo esc_html($rotc_ig['caption'] !== '' ? $rotc_ig['caption'] : __('See the latest post', 'rotc-theme')); ?></span>
        </span>
      </a>
    <?php endif; ?>
    <a class="rotc-media-cta" href="<?php echo esc_url($rotc_ig_profile); ?>" target="_blank" rel="noopener"><?php echo esc_html(sprintf(__('Follow @%s', 'rotc-theme'), $rotc_ig_handle)); ?> &rarr;</a>
  </section>
</div>
<?php if ($rotc_pod): ?>
<script>
(function () {
  var box = document.querySelector('.rotc-media-pod');
  if (!box) return;
  var btn = box.querySelector('.rotc-media-play'), a = box.querySelector('audio');
  btn.addEventListener('click', function () { a.paused ? a.play() : a.pause(); });
  a.addEventListener('play', function () { box.classList.add('is-playing'); btn.setAttribute('aria-label', 'Pause'); });
  ['pause', 'ended'].forEach(function (ev) {
    a.addEventListener(ev, function () { box.classList.remove('is-playing'); btn.setAttribute('aria-label', 'Play the latest episode'); });
  });
})();
</script>
<?php endif; ?>
