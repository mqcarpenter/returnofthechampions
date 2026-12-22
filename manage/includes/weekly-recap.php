<?php
/**
 * includes/weekly-recap.php
 * Builds a full written recap article for one week's matchups from
 * real MFL score data (TYPE=weeklyResults) -- for the front page's
 * interactive recap hub and the standalone scores/weekly-recap-
 * article.php page. Both share this one data builder + paragraph
 * generator so there's a single source of truth for what the article
 * says, not two copies that can drift apart.
 *
 * Why this exists instead of pulling MFL's own Fantasy Recaps text
 * (myfantasyleague.com/options?O=177): confirmed live that content
 * isn't reachable through the API at all. Hit api.myfantasyleague.com
 * with a deliberately invalid TYPE and read back MFL's own "needs to
 * be one of the following" error, which enumerates every valid export
 * type -- there is no recap/preview/news type in that list. That
 * licensed narrative text (Genius Sports) just isn't exposed, matching
 * the same restriction already found on Player News. So instead of
 * scraping/porting MFL's copy, this generates our own recap from real
 * data we're actually allowed to pull:
 *
 * - Full box score for both sides (every starter's fantasy points),
 *   final score, and result -- TYPE=weeklyResults.
 * - "Left points on the bench" callout, computed from weeklyResults'
 *   own optimal-lineup fields (opt_pts / optimal vs starters).
 * - Positional week-rank for each side's top performer ("3rd-best TE
 *   performance in the league this week"), computed by ranking every
 *   NFL player at that position against the real league-wide
 *   TYPE=playerScores pool for that week, using TYPE=players (no
 *   PLAYERS filter -- confirmed live this returns the full ~2800-
 *   player DB with position included) for the position lookup. Built
 *   entirely from fantasy points, never raw box-score stats -- MFL's
 *   ToS doesn't allow exposing those via the API, so individual stat
 *   lines ("281 passing yards and 1 TD") are the one thing this can't
 *   replicate that MFL's own article has.
 * - Next week's opponent + their record, from TYPE=schedule.
 * - Records shown are each franchise's FINAL record for $year
 *   (TYPE=leagueStandings), not their record entering week $week --
 *   a deliberate simplification for a placeholder built from an
 *   already-completed past season (see the comment at that fetch).
 *
 * Flavor lines: one closing line per matchup, picked from Matteo's
 * curated bank (includes/recap-phrases.php) rather than a fabricated
 * quote attributed to a real person. Picked deterministically (seeded
 * by franchise+week+category) so a given matchup shows the same line
 * on every reload instead of flickering, and picked from whichever
 * category fits the result (blowout / nail-biter / bench-mismanagement
 * / general).
 *
 * Player mentions throughout (top performers, bench-miss callouts,
 * full box scores) are wrapped in the same hoverable widget
 * rosters.php uses (includes/player-hover.php) -- a caller must call
 * rotc_player_hover_widget() once on the page for these to work.
 */

require_once __DIR__ . '/helmets.php';
require_once __DIR__ . '/player-hover.php';
require_once __DIR__ . '/recap-phrases.php';

/**
 * Categories that read as generic broadcast-style color commentary --
 * safe to weave into any matchup regardless of who's actually playing,
 * since none of them name a real person tied to a real quote or claim
 * to report a specific real event. Openers and closers are handled
 * separately (they bookend the article, not mixed into the middle).
 */
const ROTC_RECAP_COLOR_CATEGORIES = [
    'crowdAtmosphere', 'stadiumConcessions', 'playerPuns', 'gamePlay',
    'keyPlays', 'fanEngagement', 'genericDetails', 'additionalGameAction',
    'environmentDetails', 'deepCutPuns', 'moreGameAction',
    'fanStadiumEnergy', 'finalElements',
    // Second, distinct voice (internet/fantasy-manager banter rather
    // than broadcast-announcer) -- added alongside the original
    // categories above so two nearby games are far less likely to draw
    // from the exact same small pool. See recap-phrases.php's doc
    // comment for why this was needed.
    'fantasyManagerReactions', 'leagueChatBanter', 'waiverWireAndRosterTalk',
    'statlineHotTakes',
    // Third voice: broadcast-personality register (debate-show heat,
    // X's-and-O's breakdown, exuberant play-by-play calls, news-style
    // wrap-ups) -- bulks up the original announcer register itself
    // rather than adding another internet-culture angle. See
    // recap-phrases.php's doc comment for provenance.
    'debateShowHeat', 'analystBreakdown', 'playByPlayCalls', 'gameRecapWrap',
];

/**
 * Deterministically picks $count distinct lines from the merged pool
 * of the given phrase-bank categories, seeded so the same $seed always
 * returns the same lines (stable on reload, not flickering on every
 * request). Returns fewer than $count if the pool is too small/empty.
 */
/**
 * $exclude (optional) removes lines already used elsewhere THIS WEEK
 * (a different game's opener/closer/color lines -- see the $usedX
 * reference params on rotc_recap_paragraphs()) from the candidate pool
 * before picking, so a full week's slate of games can never repeat the
 * same line across two different matchups. Falls back to the
 * unfiltered pool if excluding would leave fewer candidates than
 * $count -- with these pool sizes that should never actually happen,
 * but it's the difference between "no repeats" and "no output" if a
 * pool were ever small enough to run dry mid-week.
 */
function rotc_recap_pick_phrases(string $seed, array $categories, int $count, array $exclude = []): array {
    $pool = [];
    foreach ($categories as $cat) {
        $pool = array_merge($pool, ROTC_RECAP_PHRASE_BANK[$cat] ?? []);
    }
    if ($exclude) {
        $filtered = array_values(array_diff($pool, $exclude));
        if (count($filtered) >= $count) $pool = $filtered;
    }
    if (!$pool) return [];
    $picked = [];
    $tries = 0;
    $maxTries = $count * 8;
    while (count($picked) < min($count, count($pool)) && $tries < $maxTries) {
        $i = crc32($seed . '#' . $tries) % count($pool);
        $val = $pool[$i];
        if (!in_array($val, $picked, true)) $picked[] = $val;
        $tries++;
    }
    return $picked;
}

function rotc_recap_pick_phrase(string $seed, array $categories, array $exclude = []): string {
    $picked = rotc_recap_pick_phrases($seed, $categories, 1, $exclude);
    return $picked ? $picked[0] : '';
}

function rotc_ordinal(int $n): string {
    if ($n % 100 >= 11 && $n % 100 <= 13) return $n . 'th';
    switch ($n % 10) {
        case 1: return $n . 'st';
        case 2: return $n . 'nd';
        case 3: return $n . 'rd';
        default: return $n . 'th';
    }
}

/**
 * Ranks $playerId among every NFL player at $position for that week,
 * using the real league-wide TYPE=playerScores pool (not just this
 * league's rostered players) -- matches the "3rd-ranked TE this week"
 * style MFL's own page uses, but built entirely from fantasy points,
 * never raw stats.
 * @return array|null ['rank'=>int,'total'=>int] or null if not found.
 */
function rotc_positional_week_rank(string $playerId, string $position, array $weekScores, array $positionMap): ?array {
    if ($position === '') return null;
    $pool = [];
    foreach ($weekScores as $pid => $score) {
        if (($positionMap[$pid] ?? '') === $position) $pool[$pid] = $score;
    }
    if (!isset($pool[$playerId])) return null;
    arsort($pool);
    $ids = array_keys($pool);
    $rank = array_search($playerId, $ids, true);
    return $rank === false ? null : ['rank' => $rank + 1, 'total' => count($ids)];
}

/**
 * Small inline headshot for a game's top performer -- used in recap
 * cards/tiles so the article shows the star's face up front instead of
 * only on hover (rotc_player_hover_span() still wraps their name in the
 * body text for the bio-card hover). Returns '' if there's no
 * top performer or no ESPN photo for them (no broken-image box).
 */
function rotc_recap_top_performer_photo(?array $topPerformer, string $class = 'rotc-recap-tp-photo'): string {
    if (!$topPerformer) return '';
    $photo = rotc_espn_photo($topPerformer['pd'] ?? null);
    if (!$photo) return '';
    return '<img src="' . htmlspecialchars($photo) . '" alt="' . htmlspecialchars($topPerformer['name']) . '" class="' . htmlspecialchars($class) . '" loading="lazy" onerror="this.remove()">';
}

/**
 * One flowing sentence covering the result + a side's top performer
 * (+ that side's bench-miss callout, if any), meant to be used as one
 * half of a two-paragraph article body (winner paragraph / loser
 * paragraph). $resultLead is prepended only when non-empty (used for
 * the winner's paragraph, which opens with the final score).
 */
function rotc_recap_side_paragraph(array $side, string $resultLead, int $week): string {
    $out = $resultLead;
    $tp = $side['topPerformer'];
    if ($tp) {
        $rankTxt = '';
        if ($tp['positionRank']) {
            $rankTxt = ' &mdash; the ' . rotc_ordinal($tp['positionRank']['rank']) . '-best ' . htmlspecialchars($tp['pd']['position'] ?? '') . ' performance in the league this week';
        }
        $out .= ($out !== '' ? ' ' : '') . htmlspecialchars($side['name'] . ' got a big lift from ')
            . rotc_player_hover_span($tp['name'], $tp['pd'], ['Week ' . $week . ' Score' => number_format($tp['score'], 1) . ' pts'])
            . ', who put up ' . htmlspecialchars(number_format($tp['score'], 1)) . ' fantasy points' . $rankTxt . '.';
    }
    if ($side['benchMiss'] && $side['optPts'] && ($side['optPts'] - $side['score']) >= 3) {
        $out .= ' ' . htmlspecialchars($side['name'] . ' left points on the table, too -- ')
            . rotc_player_hover_span($side['benchMiss']['name'], $side['benchMiss']['pd'], ['Left on Bench' => number_format($side['benchMiss']['score'], 1) . ' pts'])
            . htmlspecialchars(' sat on the bench for ' . number_format($side['benchMiss']['score'], 1) . ' unused points, with a best-possible lineup worth ' . number_format($side['optPts'], 2) . '.');
    }
    return $out;
}

/**
 * Builds the full article body as four paragraphs -- opener + winner's
 * storyline, loser's storyline, a color/atmosphere beat pulled from
 * Matteo's phrase bank, and a closing look-ahead + sign-off. Shared by
 * both the front-page interactive hub and the standalone recap
 * article page so the two always say the same thing.
 *
 * The color lines (crowd noise, stadium details, generic play-by-play
 * flourishes, etc.) are picked from Matteo's bank and woven in as
 * connective flavor around the real facts (real score, real top
 * performer, real bench-miss, real next opponent) -- same idea as a
 * broadcast using hype lines between real play calls. They're never
 * substituted for the factual sentences, only added alongside them.
 *
 * $usedOpeners/$usedClosers/$usedColorLines are optional BY-REFERENCE
 * accumulators: a caller looping over every game in one week (both
 * templates/weekly-recap-hub.php and scores/weekly-recap-article.php
 * do exactly this) should declare three empty arrays once before the
 * loop and pass the SAME three variables into every call for that
 * week -- each call then excludes whatever's already landed in them
 * and adds its own picks before returning, so no two games in the same
 * week's slate can ever open, close, or color-comment with the same
 * line. Omit them (or pass fresh arrays) for a one-off call outside a
 * week-wide loop; the picks still work, just without that guarantee.
 *
 * @return array ['p1'=>html, 'p2'=>html, 'p3'=>?html, 'p4'=>?html]
 */
function rotc_recap_paragraphs(array $winner, array $loser, array $game, int $week, array &$usedOpeners = [], array &$usedClosers = [], array &$usedColorLines = []): array {
    $seed = $winner['id'] . '-' . $loser['id'] . '-' . $week;

    $resultLead = $game['margin'] < 3
        ? htmlspecialchars($winner['name'] . ' edged out ' . $loser['name'] . ' by just ' . $game['margin'] . ' points.')
        : ($game['margin'] > 40
            ? htmlspecialchars($winner['name'] . ' blew past ' . $loser['name'] . ' by ' . $game['margin'] . ' points.')
            : htmlspecialchars($winner['name'] . ' beat ' . $loser['name'] . ' ' . number_format($winner['score'], 2) . "\u{2013}" . number_format($loser['score'], 2) . '.'));

    $opener = rotc_recap_pick_phrase($seed . '-opener', ['openers'], $usedOpeners);
    if ($opener !== '') $usedOpeners[] = $opener;
    $p1 = ($opener !== '' ? htmlspecialchars($opener) . ' ' : '') . rotc_recap_side_paragraph($winner, $resultLead, $week);

    $p2 = rotc_recap_side_paragraph($loser, htmlspecialchars($loser['name'] . " couldn\u{2019}t quite complete the comeback."), $week);

    // Blowouts/nail-biters get their own margin-specific flavor
    // category mixed into the general pool (rather than replacing it),
    // so a lopsided or razor-thin result has a real chance of drawing a
    // line that actually fits it, on top of the always-available
    // generic categories.
    $colorCategories = ROTC_RECAP_COLOR_CATEGORIES;
    if ($game['category'] === 'Blowout') $colorCategories[] = 'blowoutRoast';
    if ($game['category'] === 'Nail-Biter') $colorCategories[] = 'nailBiterNerves';

    $colorLines = rotc_recap_pick_phrases($seed . '-color', $colorCategories, 2, $usedColorLines);
    foreach ($colorLines as $cl) $usedColorLines[] = $cl;
    $p3 = $colorLines ? implode(' ', array_map('htmlspecialchars', $colorLines)) : null;

    $p4parts = [];
    if ($winner['nextOpponent']) $p4parts[] = htmlspecialchars('Up next, ' . $winner['name'] . ' face the (' . $winner['nextOpponent']['record'] . ') ' . $winner['nextOpponent']['name'] . '.');
    if ($loser['nextOpponent']) $p4parts[] = htmlspecialchars($loser['name'] . ' look to bounce back against the (' . $loser['nextOpponent']['record'] . ') ' . $loser['nextOpponent']['name'] . '.');
    $closer = rotc_recap_pick_phrase($seed . '-closer', ['closers'], $usedClosers);
    if ($closer !== '') { $usedClosers[] = $closer; $p4parts[] = htmlspecialchars($closer); }
    $p4 = $p4parts ? implode(' ', $p4parts) : null;

    return ['p1' => $p1, 'p2' => $p2, 'p3' => $p3, 'p4' => $p4];
}

/**
 * @return array|null null if no data. Otherwise: ['year'=>,'week'=>,
 *   'games'=>[game, ...]] ordered Game-of-the-Week first, where each
 *   game is: ['a'=>fullSide,'b'=>fullSide,'margin'=>float,
 *   'category'=>string,'isGameOfWeek'=>bool,
 *   'isPlayoffs'=>bool], and each fullSide is: ['id','name','abbrev',
 *   'icon','helmet','helmetFlip','score','optPts','result','record',
 *   'boxScore'=>[['name','pd','position','score'], ...],
 *   'topPerformer'=>['name','pd','score','positionRank'=>['rank','total']|null]|null,
 *   'benchMiss'=>['name','pd','score']|null,
 *   'nextOpponent'=>['name','abbrev','record']|null].
 */
/**
 * Determines the most recently COMPLETED week of $year's fantasy
 * season, so the recap can auto-advance without anyone manually
 * swapping a hardcoded week number. Confirmed live against a real
 * completed season (2025): TYPE=league exposes 'endWeek' (17 for this
 * league, covering the 3-week playoff bracket after a 14-week regular
 * season -- also confirmed via 'lastRegularSeasonWeek'), and
 * TYPE=nflSchedule gives each week's real per-game kickoff unix
 * timestamps.
 *
 * A week counts as "complete" once 4 hours have passed since its
 * LATEST kickoff -- long enough for a Monday Night Football game
 * (kickoff ~8:15pm ET) to have finished and scores to have settled.
 * That lands the rollover in the early hours of Tuesday morning for a
 * normal week without hardcoding "Tuesday" anywhere -- it's driven by
 * the real schedule, so a week with no Monday game (e.g. a bye-heavy
 * week, or a relocated game) still rolls over correctly whenever ITS
 * last game actually ends.
 *
 * Walks forward from Week 1 rather than jumping to a guessed week,
 * stopping at the first week that isn't complete yet (or has no
 * schedule at all, e.g. past $endWeek or before the season is
 * published) -- so it always returns the LATEST complete week, not
 * just any complete week.
 *
 * @return array|null ['year'=>,'week'=>] or null if no week has
 *   completed yet this season (preseason, or before Week 1 kicks off).
 */
function rotc_current_recap_week(int $year): ?array {
    static $mem = [];
    if (array_key_exists($year, $mem)) return $mem[$year];

    $cacheKey = 'current-recap-week-' . MFL_LEAGUE_ID . '-' . $year;
    $cached = rotc_derived_cache_get($cacheKey, 900);
    if (is_array($cached) && array_key_exists('result', $cached)) {
        $mem[$year] = $cached['result'];
        return $mem[$year];
    }

    mfl_prefetch([
        ['type' => 'league',      'year' => $year, 'ttl' => 86400, 'params' => [],           'includeLeague' => true],
        ['type' => 'nflSchedule', 'year' => $year, 'ttl' => 21600, 'params' => ['W' => 'ALL'], 'includeLeague' => false],
    ]);

    $leagueRaw = mfl_cached_get_year('league', $year, 86400, []);
    $endWeek = (int) ($leagueRaw['league']['endWeek'] ?? 17);
    if ($endWeek < 1) $endWeek = 17;

    $allWeeks = rotc_nfl_schedule_all_weeks($year, 21600, $endWeek);
    $now = time();
    $completedWeek = null;
    for ($w = 1; $w <= $endWeek; $w++) {
        $games = $allWeeks[$w] ?? [];
        if (!$games) break; // no published schedule for this week -- stop here.

        $lastKickoff = 0;
        foreach ($games as $g) {
            $k = (int) ($g['kickoff'] ?? 0);
            if ($k > $lastKickoff) $lastKickoff = $k;
        }
        if ($lastKickoff === 0) break;

        if ($now >= $lastKickoff + (4 * 3600)) {
            $completedWeek = $w;
        } else {
            break; // this week (and everything after it) isn't done yet.
        }
    }

    $result = $completedWeek ? ['year' => $year, 'week' => $completedWeek] : null;
    rotc_derived_cache_set($cacheKey, ['result' => $result]);
    $mem[$year] = $result;
    return $result;
}

/**
 * Pre-builds [playerId => ['rank' => int, 'total' => int]] for every scored
 * player in a single O(N log N) pass per position instead of re-scanning and
 * re-sorting all 3,000 scores once per matchup side.
 */
function rotc_build_positional_week_ranks(array $weekScores, array $positionMap): array {
    $byPos = [];
    foreach ($weekScores as $pid => $score) {
        $pos = $positionMap[$pid] ?? '';
        if ($pos === '') continue;
        $byPos[$pos][$pid] = $score;
    }
    $ranks = [];
    foreach ($byPos as $pos => $pool) {
        arsort($pool);
        $total = count($pool);
        $r = 0;
        foreach ($pool as $pid => $sc) {
            $r++;
            $ranks[$pid] = ['rank' => $r, 'total' => $total];
        }
    }
    return $ranks;
}

/**
 * MFL posts a finished week's scores some hours after its last game (later
 * still in the playoffs). Until then weeklyResults has the matchups with every
 * score at 0 and playerScores is all zeros. Data like that must never be
 * cached as the week's result, or the recap shows 0.00-0.00 for a day.
 */
function rotc_recap_results_posted($raw): bool {
    foreach (mfl_normalize_list($raw['weeklyResults']['matchup'] ?? null) as $m) {
        foreach (mfl_normalize_list($m['franchise'] ?? null) as $side) {
            if ((float) ($side['score'] ?? 0) > 0) return true;
        }
    }
    return false;
}
function rotc_recap_player_scores_posted($raw): bool {
    foreach (mfl_normalize_list($raw['playerScores']['playerScore'] ?? null) as $row) {
        if ((float) ($row['score'] ?? 0) != 0) return true;
    }
    return false;
}
function rotc_recap_article_scored(?array $article): bool {
    foreach ($article['games'] ?? [] as $g) {
        if ((float) ($g['a']['score'] ?? 0) > 0 || (float) ($g['b']['score'] ?? 0) > 0) return true;
    }
    return false;
}

function rotc_weekly_recap_article(int $year, int $week): ?array {
    static $mem = [];
    $memKey = $year . ':' . $week;
    if (array_key_exists($memKey, $mem)) return $mem[$memKey];

    $ttl = ($year < (int) MFL_YEAR) ? 604800 : 86400;
    $cacheKey = 'weekly-recap-' . MFL_LEAGUE_ID . '-' . $year . '-' . $week;
    $cached = rotc_derived_cache_get($cacheKey, $ttl);
    if (is_array($cached) && rotc_recap_article_scored($cached)) {
        $mem[$memKey] = $cached;
        return $cached;
    }

    // Prefetch every MFL call this week's recap needs in a single parallel wave.
    mfl_prefetch([
        ['type' => 'league',          'year' => (int) MFL_YEAR, 'ttl' => 86400, 'params' => []],
        ['type' => 'weeklyResults',   'year' => $year, 'ttl' => $ttl, 'params' => ['W' => $week], 'isValid' => 'rotc_recap_results_posted'],
        ['type' => 'leagueStandings', 'year' => $year, 'ttl' => $ttl, 'params' => ['ALL' => 1]],
        ['type' => 'schedule',        'year' => $year, 'ttl' => $ttl, 'params' => ['W' => $week + 1]],
        ['type' => 'playerScores',    'year' => $year, 'ttl' => $ttl, 'params' => ['W' => $week, 'COUNT' => 3000], 'isValid' => 'rotc_recap_player_scores_posted'],
        ['type' => 'players',         'year' => $year, 'ttl' => ($year < (int) MFL_YEAR) ? 604800 : 43200, 'params' => ['DETAILS' => 1], 'includeLeague' => false],
    ]);

    $franchises = mfl_franchises();
    $raw = mfl_cached_get_year('weeklyResults', $year, $ttl, ['W' => $week], true, 'rotc_recap_results_posted');
    $matchups = mfl_normalize_list($raw['weeklyResults']['matchup'] ?? null);
    if (!$matchups) {
        // Also the "scores not posted yet" case: the validator turns that into null.
        $mem[$memKey] = null;
        return null;
    }

    $standingsRaw = mfl_cached_get_year('leagueStandings', $year, $ttl, ['ALL' => 1]);
    $records = [];
    foreach (mfl_normalize_list($standingsRaw['leagueStandings']['franchise'] ?? null) as $row) {
        $records[$row['id']] = $row['h2hwlt'] ?? '';
    }

    $nextOpponents = [];
    $nextRaw = mfl_cached_get_year('schedule', $year, $ttl, ['W' => $week + 1]);
    foreach (mfl_normalize_list($nextRaw['schedule']['weeklySchedule']['matchup'] ?? null) as $m) {
        $sides = mfl_normalize_list($m['franchise'] ?? null);
        if (count($sides) < 2) continue;
        [$x, $y] = $sides;
        $nextOpponents[$x['id']] = $y['id'];
        $nextOpponents[$y['id']] = $x['id'];
    }

    $positionMap = rotc_player_position_map($year);
    $weekScores = [];
    $scoresRaw = mfl_cached_get_year('playerScores', $year, $ttl, ['W' => $week, 'COUNT' => 3000], true, 'rotc_recap_player_scores_posted');
    foreach (mfl_normalize_list($scoresRaw['playerScores']['playerScore'] ?? null) as $row) {
        if (!empty($row['id']) && $row['score'] !== '') $weekScores[$row['id']] = (float) $row['score'];
    }
    $posRanks = rotc_build_positional_week_ranks($weekScores, $positionMap);

    $needIds = [];
    $rawSides = [];
    foreach ($matchups as $m) {
        $sides = mfl_normalize_list($m['franchise'] ?? null);
        if (count($sides) < 2) continue;
        $pair = [];
        foreach ($sides as $s) {
            $players = mfl_normalize_list($s['player'] ?? null);
            $scoreById = [];
            foreach ($players as $p) { if (!empty($p['id'])) $scoreById[$p['id']] = (float) ($p['score'] ?? 0); }

            $starterIds = array_filter(explode(',', $s['starters'] ?? ''));
            $starterSet = array_flip($starterIds);
            $optimalIds = array_filter(explode(',', $s['optimal'] ?? ''));
            $benchMissId = null; $benchMissScore = -1.0;
            foreach ($optimalIds as $oid) {
                if (isset($starterSet[$oid])) continue;
                $sc = $scoreById[$oid] ?? 0;
                if ($sc > $benchMissScore) { $benchMissScore = $sc; $benchMissId = $oid; }
            }

            $topId = null; $topScore = -1.0;
            foreach ($starterIds as $sid) {
                $sc = $scoreById[$sid] ?? 0;
                if ($sc > $topScore) { $topScore = $sc; $topId = $sid; }
            }

            foreach ($starterIds as $sid) $needIds[$sid] = true;
            if ($benchMissId) $needIds[$benchMissId] = true;

            $fid = $s['id'] ?? '';
            $pair[] = [
                'id' => $fid, 'starterIds' => $starterIds, 'scoreById' => $scoreById,
                'topId' => $topId, 'topScore' => $topScore > 0 ? $topScore : null,
                'benchMissId' => $benchMissId, 'benchMissScore' => $benchMissScore > 0 ? $benchMissScore : null,
                'score' => (float) ($s['score'] ?? 0), 'optPts' => isset($s['opt_pts']) ? (float) $s['opt_pts'] : null,
                'result' => $s['result'] ?? '',
            ];
        }
        if (count($pair) < 2) continue;
        $rawSides[] = ['a' => $pair[0], 'b' => $pair[1], 'isPlayoffs' => ($m['regularSeason'] ?? '1') === '0'];
    }
    if (!$rawSides) {
        $mem[$memKey] = null;
        return null;
    }

    $resolved = rotc_resolve_players(array_keys($needIds), $year, true);
    $playerData = [];
    foreach ($resolved as $pid => $p) {
        $name = (string) ($p['name'] ?? '');
        if (strpos($name, ',') !== false) {
            [$last, $first] = array_map('trim', explode(',', $name, 2));
            $p['name'] = "$first $last";
        }
        $playerData[$pid] = $p;
    }

    $games = [];
    foreach ($rawSides as $rs) {
        $fullSides = [];
        foreach (['a', 'b'] as $key) {
            $raw = $rs[$key];
            $fid = $raw['id'];

            $boxScore = [];
            foreach ($raw['starterIds'] as $sid) {
                $pd = $playerData[$sid] ?? null;
                $boxScore[] = [
                    'name' => $pd['name'] ?? ('Player #' . $sid), 'pd' => $pd,
                    'position' => $pd['position'] ?? '', 'score' => $raw['scoreById'][$sid] ?? 0,
                ];
            }

            $topPerformer = null;
            if ($raw['topId']) {
                $pd = $playerData[$raw['topId']] ?? null;
                $topPerformer = [
                    'name' => $pd['name'] ?? 'Unknown', 'pd' => $pd, 'score' => $raw['topScore'],
                    'positionRank' => $pd ? ($posRanks[$raw['topId']] ?? null) : null,
                ];
            }

            $benchMiss = null;
            if ($raw['benchMissId'] && $raw['benchMissScore'] && $raw['benchMissScore'] >= 3) {
                $pd = $playerData[$raw['benchMissId']] ?? null;
                $benchMiss = ['name' => $pd['name'] ?? 'Unknown', 'pd' => $pd, 'score' => $raw['benchMissScore']];
            }

            $oppId = $nextOpponents[$fid] ?? null;
            $nextOpponent = $oppId ? [
                'name' => $franchises[$oppId]['name'] ?? $oppId,
                'abbrev' => $franchises[$oppId]['abbrev'] ?? $oppId,
                'record' => $records[$oppId] ?? '',
            ] : null;

            $fullSides[$key] = [
                'id' => $fid,
                'name' => $franchises[$fid]['name'] ?? ('Franchise ' . $fid),
                'abbrev' => $franchises[$fid]['abbrev'] ?? $fid,
                'icon' => $franchises[$fid]['icon'] ?? '',
                'helmet' => rotc_helmet_src($fid, 'right'),
                'helmetFlip' => rotc_helmet_flip($fid, 'right'),
                'score' => $raw['score'], 'optPts' => $raw['optPts'], 'result' => $raw['result'],
                'record' => $records[$fid] ?? '',
                'boxScore' => $boxScore, 'topPerformer' => $topPerformer, 'benchMiss' => $benchMiss,
                'nextOpponent' => $nextOpponent,
            ];
        }

        $margin = round(abs($fullSides['a']['score'] - $fullSides['b']['score']), 2);
        $category = $margin < 3 ? 'Nail-Biter' : ($margin > 40 ? 'Blowout' : 'Result');

        $games[] = [
            'a' => $fullSides['a'], 'b' => $fullSides['b'], 'margin' => $margin,
            'category' => $category,
            'isPlayoffs' => $rs['isPlayoffs'],
        ];
    }

    usort($games, function ($x, $y) { return $x['margin'] <=> $y['margin']; });
    foreach ($games as $i => &$g) { $g['isGameOfWeek'] = $i === 0; }
    unset($g);

    $article = ['year' => $year, 'week' => $week, 'games' => $games];
    if (!rotc_recap_article_scored($article)) {
        $mem[$memKey] = null;
        return null;
    }
    rotc_derived_cache_set($cacheKey, $article);
    $mem[$memKey] = $article;
    return $article;
}

/**
 * Prefetch all underlying MFL endpoints for weeks 1..$throughWeek in parallel
 * when building season-wide recap summaries on a cold cache.
 */
function rotc_recap_prefetch_weeks(int $year, int $throughWeek): void {
    $ttl = ($year < (int) MFL_YEAR) ? 604800 : 86400;
    $reqs = [
        ['type' => 'league',          'year' => (int) MFL_YEAR, 'ttl' => 86400, 'params' => []],
        ['type' => 'leagueStandings', 'year' => $year, 'ttl' => $ttl, 'params' => ['ALL' => 1]],
        ['type' => 'players',         'year' => $year, 'ttl' => ($year < (int) MFL_YEAR) ? 604800 : 43200, 'params' => ['DETAILS' => 1], 'includeLeague' => false],
    ];
    for ($w = 1; $w <= $throughWeek; $w++) {
        if (rotc_derived_cache_get('weekly-recap-' . MFL_LEAGUE_ID . '-' . $year . '-' . $w, $ttl) !== null) {
            continue;
        }
        $reqs[] = ['type' => 'weeklyResults', 'year' => $year, 'ttl' => $ttl, 'params' => ['W' => $w], 'isValid' => 'rotc_recap_results_posted'];
        $reqs[] = ['type' => 'schedule',      'year' => $year, 'ttl' => $ttl, 'params' => ['W' => $w + 1]];
        $reqs[] = ['type' => 'playerScores',  'year' => $year, 'ttl' => $ttl, 'params' => ['W' => $w, 'COUNT' => 3000], 'isValid' => 'rotc_recap_player_scores_posted'];
    }
    mfl_prefetch($reqs);
}

function rotc_season_top_games(int $year, int $throughWeek, int $limit = 4): array {
    $ttl = ($year < (int) MFL_YEAR) ? 604800 : 86400;
    $cacheKey = 'season-top-games-' . MFL_LEAGUE_ID . '-' . $year . '-' . $throughWeek . '-' . $limit;
    $cached = rotc_derived_cache_get($cacheKey, $ttl);
    // A list saved while a week still had 0-0 placeholder scores is rebuilt.
    $unscored = function ($g) { return (float) ($g['a']['score'] ?? 0) + (float) ($g['b']['score'] ?? 0) <= 0; };
    if (is_array($cached) && !array_filter($cached, $unscored)) return $cached;

    rotc_recap_prefetch_weeks($year, $throughWeek);
    $all = [];
    for ($w = 1; $w <= $throughWeek; $w++) {
        $wk = rotc_weekly_recap_article($year, $w);
        if (!$wk) continue;
        foreach ($wk['games'] as $g) {
            $g['week'] = $w;
            $all[] = $g;
        }
    }
    usort($all, function ($x, $y) {
        if ($x['margin'] !== $y['margin']) return $x['margin'] <=> $y['margin'];
        $xTotal = $x['a']['score'] + $x['b']['score'];
        $yTotal = $y['a']['score'] + $y['b']['score'];
        return $yTotal <=> $xTotal;
    });
    $out = array_slice($all, 0, $limit);
    if ($out) rotc_derived_cache_set($cacheKey, $out);
    return $out;
}

function rotc_recap_archive_weeks(int $year, int $throughWeek): array {
    $ttl = ($year < (int) MFL_YEAR) ? 604800 : 86400;
    $cacheKey = 'recap-archive-weeks-' . MFL_LEAGUE_ID . '-' . $year . '-' . $throughWeek;
    $cached = rotc_derived_cache_get($cacheKey, $ttl);
    $unscored = function ($r) { return (float) ($r['winner']['score'] ?? 0) <= 0; };
    if (is_array($cached) && !array_filter($cached, $unscored)) return $cached;

    rotc_recap_prefetch_weeks($year, $throughWeek);
    $out = [];
    for ($w = $throughWeek; $w >= 1; $w--) {
        $wk = rotc_weekly_recap_article($year, $w);
        if (!$wk || !$wk['games']) continue;
        $g = $wk['games'][0]; // Game of the Week for that week.
        $winner = $g['a']['score'] >= $g['b']['score'] ? $g['a'] : $g['b'];
        $loser  = $g['a']['score'] >= $g['b']['score'] ? $g['b'] : $g['a'];
        $out[] = [
            'week' => $w,
            'winner' => ['id' => $winner['id'], 'name' => $winner['name'], 'abbrev' => $winner['abbrev'], 'score' => $winner['score']],
            'loser'  => ['id' => $loser['id'],  'name' => $loser['name'],  'abbrev' => $loser['abbrev'],  'score' => $loser['score']],
            'margin' => $g['margin'],
            'gameCount' => count($wk['games']),
        ];
    }
    if ($out) rotc_derived_cache_set($cacheKey, $out);
    return $out;
}
