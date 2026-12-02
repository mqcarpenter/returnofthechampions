<?php
/**
 * api/wp-media.php
 * JSON bridge for the WordPress theme's compact "Listen + Follow" sidebar
 * card (wp-content/themes/rotc-theme/template-parts/sidebar-media.php):
 * the latest podcast episode and the latest Instagram post. It works the same
 * way as api/wp-feed.php: the theme fetches this server-side and caches it
 * in a transient, so the two apps share only this small JSON contract.
 *
 * Instagram calls rotc_fetch_instagram_posts(7), the same count the
 * front page uses, so both share one file cache and this adds no
 * Instagram API calls.
 *
 * Output shape:
 * {
 *   "podcast": { "show", "title", "number", "date", "duration", "audio",
 *                "page", "feed", "cover" } | null,
 *   "instagram": { "url", "image", "caption", "time" } | null,
 *   "instagram_handle": string, "instagram_profile": string
 * }
 * Either section can be null independently.
 */

$configPath = getenv('ROTC_CONFIG_PATH') ?: (dirname($_SERVER['DOCUMENT_ROOT']) . '/config.php');
header('Content-Type: application/json');
header('Cache-Control: public, max-age=300');

if (file_exists($configPath)) {
    require_once $configPath;   // Instagram token lives here; the podcast needs nothing from it
}
require_once __DIR__ . '/../includes/podcast.php';
require_once __DIR__ . '/../includes/instagram-feed.php';

$out = ['podcast' => null, 'instagram' => null,
        'instagram_handle' => 'returnofthechampions', 'instagram_profile' => 'https://www.instagram.com/returnofthechampions/'];

try {
    $ep = rotc_podcast_latest();
    if ($ep) {
        $out['podcast'] = [
            'show'     => 'The Buckley Championship Hour',
            'title'    => (string) $ep['title'],
            'number'   => (int) ($ep['number'] ?? 0),
            'date'     => rotc_podcast_date($ep),
            'duration' => rotc_podcast_hms((int) ($ep['duration'] ?? 0)),
            'audio'    => rotc_podcast_audio_url($ep),
            'page'     => rotc_podcast_page_url(),
            'feed'     => rotc_podcast_feed_url(),
            'cover'    => ROTC_PODCAST_SITE . '/manage/podcast/cover-thumb.jpg',
        ];
    }
} catch (Throwable $e) {
    error_log('wp-media podcast: ' . $e->getMessage());
}

try {
    $out['instagram_handle'] = rotc_instagram_handle();
    $out['instagram_profile'] = rotc_instagram_profile_url();
    $posts = rotc_fetch_instagram_posts(7);
    if (!empty($posts[0])) {
        $p = $posts[0];
        $caption = preg_replace('/\s+/', ' ', (string) $p['caption']);
        $out['instagram'] = [
            'url'     => $p['url'],
            'image'   => $p['image'],
            'caption' => mb_strlen($caption) > 90 ? rtrim(mb_substr($caption, 0, 88)) . '…' : $caption,
            'time'    => (int) $p['time'],
        ];
    }
} catch (Throwable $e) {
    error_log('wp-media instagram: ' . $e->getMessage());
}

echo json_encode($out);
