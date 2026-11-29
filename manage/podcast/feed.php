<?php
/**
 * podcast/feed.php -- RSS 2.0 + iTunes tags, served as /podcast/feed.xml.
 * Valid for Apple Podcasts, Spotify and plain RSS readers. Each episode's
 * guid is fixed when it is published and must never change, or apps will
 * show it again as a new episode.
 */
require_once __DIR__ . '/../includes/podcast.php';

$data = rotc_podcast_data();
$show = $data['show'];
$x = fn($s) => htmlspecialchars((string)$s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$cover = ROTC_PODCAST_SITE . '/manage/' . ($show['cover'] ?? 'podcast/cover.jpg');
$latest = rotc_podcast_latest();
$lastBuild = $latest ? date(DATE_RSS, strtotime($latest['published'])) : date(DATE_RSS);

header('Content-Type: application/rss+xml; charset=utf-8');
header('Cache-Control: public, max-age=900');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">
<channel>
  <title><?= $x($show['title'] ?? 'The ROTC Podcast') ?></title>
  <link><?= $x(rotc_podcast_page_url()) ?></link>
  <atom:link href="<?= $x(rotc_podcast_feed_url()) ?>" rel="self" type="application/rss+xml"/>
  <description><?= $x($show['description'] ?? '') ?></description>
  <language><?= $x($show['language'] ?? 'en-us') ?></language>
  <copyright>&#169; <?= date('Y') ?> <?= $x($show['author'] ?? '') ?></copyright>
  <lastBuildDate><?= $lastBuild ?></lastBuildDate>
  <image><url><?= $x($cover) ?></url><title><?= $x($show['title'] ?? '') ?></title><link><?= $x(rotc_podcast_page_url()) ?></link></image>
  <itunes:author><?= $x($show['author'] ?? '') ?></itunes:author>
  <itunes:subtitle><?= $x($show['subtitle'] ?? '') ?></itunes:subtitle>
  <itunes:summary><?= $x($show['description'] ?? '') ?></itunes:summary>
  <itunes:image href="<?= $x($cover) ?>"/>
  <itunes:type>episodic</itunes:type>
  <itunes:explicit><?= !empty($show['explicit']) ? 'true' : 'false' ?></itunes:explicit>
  <itunes:category text="<?= $x($show['category'] ?? 'Sports') ?>"><?php if (!empty($show['subcategory'])): ?><itunes:category text="<?= $x($show['subcategory']) ?>"/><?php endif; ?></itunes:category>
<?php if (!empty($show['owner_email'])): ?>
  <itunes:owner><itunes:name><?= $x($show['owner_name'] ?? '') ?></itunes:name><itunes:email><?= $x($show['owner_email']) ?></itunes:email></itunes:owner>
<?php endif; ?>
<?php foreach ($data['episodes'] as $ep): ?>
  <item>
    <title><?= $x($ep['title']) ?></title>
    <description><?= $x($ep['summary'] ?? '') ?></description>
    <itunes:summary><?= $x($ep['summary'] ?? '') ?></itunes:summary>
    <enclosure url="<?= $x(rotc_podcast_audio_url($ep)) ?>" length="<?= (int)$ep['bytes'] ?>" type="audio/mpeg"/>
    <guid isPermaLink="false"><?= $x($ep['guid']) ?></guid>
    <pubDate><?= date(DATE_RSS, strtotime($ep['published'])) ?></pubDate>
    <itunes:duration><?= (int)$ep['duration'] ?></itunes:duration>
<?php if (!empty($ep['number'])): ?>    <itunes:episode><?= (int)$ep['number'] ?></itunes:episode>
<?php endif; ?><?php if (!empty($ep['season'])): ?>    <itunes:season><?= (int)$ep['season'] ?></itunes:season>
<?php endif; ?>
    <itunes:episodeType>full</itunes:episodeType>
    <itunes:explicit><?= !empty($show['explicit']) ? 'true' : 'false' ?></itunes:explicit>
    <link><?= $x(rotc_podcast_page_url() . '#' . $ep['slug']) ?></link>
  </item>
<?php endforeach; ?>
</channel>
</rss>
