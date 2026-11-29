<?php
/**
 * includes/podcast.php
 * The ROTC Podcast: episode list, URLs and small formatters shared by
 * podcast/feed.php (the RSS feed), podcast/index.php (the episode page)
 * and templates/podcast-player.php (the front-page card).
 *
 * Data: podcast/episodes.json, written by the rotc-podcast project's
 * publish.py on the Mac and deployed with the usual git pull. Audio lives
 * in podcast/audio/ next to it. Public URLs (routed by the root
 * index.php; these must never change once people subscribe):
 *   /podcast/           episode page
 *   /podcast/feed.xml   RSS feed (Apple/Spotify/any podcast app)
 */

const ROTC_PODCAST_SITE = 'https://www.returnofthechampions.com';

function rotc_podcast_data(): array {
    static $data = null;
    if ($data !== null) return $data;
    $raw = @file_get_contents(__DIR__ . '/../podcast/episodes.json');
    $data = $raw ? (json_decode($raw, true) ?: []) : [];
    $data += ['show' => [], 'episodes' => []];
    // Newest first, by publish date.
    usort($data['episodes'], fn($a, $b) => strcmp($b['published'] ?? '', $a['published'] ?? ''));
    return $data;
}

function rotc_podcast_latest(): ?array {
    $eps = rotc_podcast_data()['episodes'];
    return $eps[0] ?? null;
}

function rotc_podcast_audio_url(array $ep): string {
    return ROTC_PODCAST_SITE . '/manage/podcast/audio/' . rawurlencode($ep['file']);
}

function rotc_podcast_page_url(): string { return ROTC_PODCAST_SITE . '/podcast/'; }
function rotc_podcast_feed_url(): string { return ROTC_PODCAST_SITE . '/podcast/feed.xml'; }

/** 754 -> "12:34", 3754 -> "1:02:34" */
function rotc_podcast_hms(int $s): string {
    return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60)
                      : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
}

function rotc_podcast_date(array $ep, string $fmt = 'M j, Y'): string {
    $t = strtotime($ep['published'] ?? '');
    return $t ? date($fmt, $t) : '';
}
