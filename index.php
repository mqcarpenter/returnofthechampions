<?php
/**
 * index.php -- the site's true document-root front controller.
 *
 * Replaces WordPress's stock stub (which just required
 * ./wp-blog-header.php). This is step 3 of the manage-owns-the-root
 * migration: WordPress core now lives in /wp/ (wp-admin, wp-includes,
 * every other root wp-*.php file -- see wp-config.php's WP_SITEURL/
 * WP_HOME/WP_CONTENT_DIR/WP_CONTENT_URL overrides for how it still
 * finds wp-content back here at the true root), reachable via the
 * existing .htaccess rewrite rule that was already sending every
 * non-file request to THIS file regardless of what's in it.
 *
 * The only decision this file makes: is this request for the bare
 * homepage, or everything else?
 *   - Bare "/" -> manage/'s own homepage (the carousel + news grid +
 *     recap hub built there), per Matteo's call that /manage/ is the
 *     mature, fully-owned app and should be the site's front door.
 *   - Everything else -> WordPress, unchanged. This covers every real
 *     WP permalink (posts, /faq/, /community/, /history/, etc.) --
 *     none of those URLs change, they're still rendered by WordPress
 *     exactly as before, just from its new /wp/ location.
 *
 * /manage/'s OWN pages (/manage/scores/standings, etc.) never reach
 * this file at all -- that's a real directory with real files, so
 * Apache serves it directly before any rewrite rule (including the
 * one that lands here) ever applies. This file only ever sees
 * requests for paths that don't correspond to a file on disk.
 */

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

// The bare homepage goes to manage/, but only when the query string has
// nothing WordPress needs. WordPress serves search (/?s=), draft previews
// (/?p=123&preview=true), shortlinks (/?p=123, /?page_id=), its feeds
// (/?feed=rss2) and the REST API (/?rest_route=) from "/" too, so any query
// key other than the ones the manage homepage itself reads (ig_debug) or
// harmless share-tracking tags falls through to WordPress below.
function rotc_root_is_manage_home(array $query): bool {
    foreach (array_keys($query) as $key) {
        $key = strtolower((string) $key);
        if ($key === 'ig_debug') continue;
        if (strncmp($key, 'utm_', 4) === 0) continue;
        if (in_array($key, ['fbclid', 'gclid', 'igshid', 'mc_cid', 'mc_eid', 'ref', 's_src'], true)) continue;
        return false;
    }
    return true;
}

if (($uri === '/' || $uri === '' || $uri === '/index.php') && rotc_root_is_manage_home($_GET)) {
    require __DIR__ . '/manage/index.php';
    exit;
}

// The ROTC Podcast. These two URLs are what subscribers' apps hold, so
// they must never move. See manage/includes/podcast.php.
if ($uri === '/podcast/feed.xml' || $uri === '/podcast/feed' || $uri === '/feed/podcast') {
    require __DIR__ . '/manage/podcast/feed.php';
    exit;
}
if ($uri === '/podcast' || $uri === '/podcast/') {
    require __DIR__ . '/manage/podcast/index.php';
    exit;
}

define('WP_USE_THEMES', true);
require __DIR__ . '/wp/wp-blog-header.php';
