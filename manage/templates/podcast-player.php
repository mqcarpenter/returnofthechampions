<?php
/**
 * podcast-player.php -- The Buckley Championship Hour (the ROTC podcast) player at the top of the front
 * page sidebar: cover, latest episode, a play button, a waveform scrubber,
 * skip back 15 / ahead 30, playback speed, and subscribe links. Older
 * episodes live on /podcast/. On desktop it stretches to the hero
 * carousel's height so the two line up. Renders nothing
 * until the first episode is published.
 *
 * The waveform is decorative (bar heights seeded from the episode guid so
 * each episode keeps its own shape); it doubles as the seek bar.
 *
 * $base (string) - site base path, from header.php
 */
require_once __DIR__ . '/../includes/podcast.php';
$pod_eps = array_slice(rotc_podcast_data()['episodes'], 0, 4);
if ($pod_eps):
$pod_ep = $pod_eps[0];
$pod_js = array_map(fn($e) => [
    'src' => rotc_podcast_audio_url($e), 'title' => $e['title'], 'guid' => $e['guid'],
    'meta' => trim((!empty($e['number']) ? 'Ep. ' . (int)$e['number'] . ' · ' : '') . rotc_podcast_date($e)),
    'dur' => (int)$e['duration'],
], $pod_eps);
?>
<div class="rotc-podp" data-eps='<?= htmlspecialchars(json_encode($pod_js), ENT_QUOTES) ?>'>
  <div class="rotc-podp-head">
    <span class="rotc-podp-mic" aria-hidden="true"></span>The Buckley Championship Hour
    <a href="/podcast/" class="rotc-podp-all">All episodes &rarr;</a>
  </div>
  <div class="rotc-podp-now">
    <img class="rotc-podp-cover" src="<?= $base ?>/podcast/cover-thumb.jpg" alt="The Buckley Championship Hour" width="128" height="128">
    <div class="rotc-podp-info">
      <div class="rotc-podp-meta" data-meta><?= htmlspecialchars($pod_js[0]['meta']) ?></div>
      <div class="rotc-podp-title" data-title><?= htmlspecialchars($pod_ep['title']) ?></div>
    </div>
  </div>
  <div class="rotc-podp-grow"></div>
  <div class="rotc-podp-wave" data-wave role="slider" tabindex="0" aria-label="Seek" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div>
  <div class="rotc-podp-times"><span data-cur>0:00</span><span data-dur><?= rotc_podcast_hms((int)$pod_ep['duration']) ?></span></div>
  <div class="rotc-podp-ctrls">
    <button type="button" class="rotc-podp-btn rotc-podp-speed" data-speed aria-label="Playback speed">1&times;</button>
    <button type="button" class="rotc-podp-btn" data-skip="-15" aria-label="Back 15 seconds"><span>15</span>&#8634;</button>
    <button type="button" class="rotc-podp-play" data-play aria-label="Play"><span class="rotc-podp-ico"></span></button>
    <button type="button" class="rotc-podp-btn" data-skip="30" aria-label="Ahead 30 seconds">&#8635;<span>30</span></button>
    <a class="rotc-podp-btn rotc-podp-dl" href="<?= htmlspecialchars(rotc_podcast_audio_url($pod_ep)) ?>" download data-dl aria-label="Download episode">&#8595;</a>
  </div>
  <div class="rotc-podp-subs">
    <span>Subscribe</span>
    <a href="<?= htmlspecialchars(rotc_podcast_feed_url()) ?>">RSS</a>
    <button type="button" data-copy="<?= htmlspecialchars(rotc_podcast_feed_url()) ?>">Copy feed link</button>
  </div>
  <audio preload="none" data-audio src="<?= htmlspecialchars(rotc_podcast_audio_url($pod_ep)) ?>"></audio>
</div>
<script>
(function () {
  var root = document.currentScript.previousElementSibling;
  var eps = JSON.parse(root.dataset.eps), a = root.querySelector('[data-audio]');
  var wave = root.querySelector('[data-wave]'), play = root.querySelector('[data-play]');
  var q = function (s) { return root.querySelector(s); };
  var N = 56, bars = [];
  for (var i = 0; i < N; i++) { var b = document.createElement('i'); wave.appendChild(b); bars.push(b); }
  function fmt(s) { s = Math.max(0, Math.floor(s || 0)); var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0'); }
  function shape(seed) { var h = 2166136261; for (var i = 0; i < seed.length; i++) { h ^= seed.charCodeAt(i); h = Math.imul(h, 16777619); }
    bars.forEach(function (b, i) { h ^= h << 13; h ^= h >>> 17; h ^= h << 5;
      var r = ((h >>> 0) % 1000) / 1000, env = 0.55 + 0.45 * Math.sin(i / N * Math.PI);
      b.style.height = Math.round(18 + 82 * r * env) + '%'; }); }
  var cur = 0;
  function load(i, autoplay) {
    cur = i; var e = eps[i]; a.src = e.src; q('[data-title]').textContent = e.title; q('[data-meta]').textContent = e.meta;
    q('[data-dur]').textContent = fmt(e.dur); q('[data-dl]').href = e.src; shape(e.guid); paint(0);
    root.querySelectorAll('[data-ep]').forEach(function (x) { x.classList.toggle('on', +x.dataset.ep === i); });
    if (autoplay) a.play();
  }
  function paint(p) { var k = Math.round(p * N); bars.forEach(function (b, i) { b.classList.toggle('on', i < k); });
    wave.setAttribute('aria-valuenow', Math.round(p * 100)); }
  function dur() { return isFinite(a.duration) && a.duration ? a.duration : eps[cur].dur; }
  play.onclick = function () { a.paused ? a.play() : a.pause(); };
  a.onplay = function () { root.classList.add('playing'); play.setAttribute('aria-label', 'Pause'); };
  a.onpause = a.onended = function () { root.classList.remove('playing'); play.setAttribute('aria-label', 'Play'); };
  a.ontimeupdate = function () { q('[data-cur]').textContent = fmt(a.currentTime); paint(a.currentTime / dur()); };
  a.onloadedmetadata = function () { q('[data-dur]').textContent = fmt(a.duration); };
  function seekTo(p) { p = Math.min(1, Math.max(0, p)); if (a.readyState < 1) { a.preload = 'metadata'; a.load(); a.addEventListener('loadedmetadata', function f() { a.removeEventListener('loadedmetadata', f); a.currentTime = p * dur(); }); } else a.currentTime = p * dur(); paint(p); }
  wave.onclick = function (ev) { var r = wave.getBoundingClientRect(); seekTo((ev.clientX - r.left) / r.width); };
  wave.onkeydown = function (ev) { if (ev.key === 'ArrowRight') a.currentTime += 10; if (ev.key === 'ArrowLeft') a.currentTime -= 10; };
  root.querySelectorAll('[data-skip]').forEach(function (b) { b.onclick = function () { a.currentTime = Math.max(0, a.currentTime + +b.dataset.skip); }; });
  var speeds = [1, 1.25, 1.5, 2], si = 0, sp = q('[data-speed]');
  sp.onclick = function () { si = (si + 1) % speeds.length; a.playbackRate = speeds[si]; sp.innerHTML = speeds[si] + '&times;'; };
  a.onratechange = function () { if (a.playbackRate !== speeds[si]) a.playbackRate = speeds[si]; };
  root.querySelectorAll('[data-ep]').forEach(function (b) { b.onclick = function () { load(+b.dataset.ep, true); }; });
  var cp = q('[data-copy]'); cp.onclick = function () { navigator.clipboard && navigator.clipboard.writeText(cp.dataset.copy).then(function () { cp.textContent = 'Copied!'; }); };
  shape(eps[0].guid);
  // Line up with the hero carousel in the main column (desktop two-column layout only).
  function fit() { var hero = document.getElementById('rotc-postcarousel');
    root.style.minHeight = (hero && window.innerWidth > 900) ? hero.offsetHeight + 'px' : ''; }
  fit(); window.addEventListener('resize', fit); window.addEventListener('load', fit);
})();
</script>
<?php endif; ?>
