#!/usr/bin/env php
<?php
/**
 * tools/rotchist_mfl_ingest.php
 *
 * Loads league history straight from the MyFantasyLeague API into the
 * rotchist_mfl_* tables that Reports -> Historical Stats (history/index.php)
 * and the history JSON API (api/history.php) read. Those pages compute every
 * record, the current-season crown, head-to-head and rivalries from these
 * tables, so keeping them current is all a weekly update needs.
 *
 * (The older rotchist_* tables came from a one-time import of mflhistory.com,
 * which the league no longer uses. Nothing here touches them, except reading
 * rotchist_team_names / rotchist_franchises to tie each season's MFL
 * franchise to one stable team identity.)
 *
 * Run on the host, where the DB lives:
 *
 *   php tools/rotchist_mfl_ingest.php                  # current season, completed weeks only (weekly cron)
 *   php tools/rotchist_mfl_ingest.php --season=2026    # one season
 *   php tools/rotchist_mfl_ingest.php --all            # rebuild every season 2004-present
 *   ... --dry-run    fetch from MFL and report what would load; no DB writes
 *   ... --quiet      print only the summary and errors (for cron mail)
 *
 * Only COMPLETED weeks of the current season are loaded (a week is complete
 * 4h after its last NFL kickoff, via rotc_current_recap_week(), the same rule
 * the homepage recap uses), so a mid-week run never stores partial scores.
 * Re-running is safe: every row upserts on its natural key, so stat
 * corrections overwrite and nothing duplicates.
 *
 * Uses the WRITE credentials from config.php (same as trade_offers_ingest.php;
 * needs SELECT/INSERT/UPDATE, plus DELETE only for --all and for clearing
 * rows of weeks MFL no longer reports):
 *
 *   define('ROTCHIST_WRITE_DB_HOST', 'localhost');
 *   define('ROTCHIST_WRITE_DB_NAME', '...');
 *   define('ROTCHIST_WRITE_DB_USER', '...');
 *   define('ROTCHIST_WRITE_DB_PASS', '...');
 *
 * Tables: manage/sql/rotchist_mfl_schema.sql.
 */

// CLI only. This folder is also blocked in manage/.htaccess; this guard keeps
// the script from running over HTTP even if that rule is ever lost.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

error_reporting(E_ALL);
ini_set('display_errors', '1');
@ini_set('memory_limit', '512M');

$root = dirname(__DIR__);
// The host keeps config.php OUTSIDE the docroot, beside it: two levels above
// manage/ (the same file pages load as dirname(DOCUMENT_ROOT)/config.php).
$configPath = getenv('ROTC_CONFIG_PATH') ?: null;
if (!$configPath) {
    foreach ([dirname($root, 2), dirname($root), $root] as $dir) {
        if (file_exists($dir . '/config.php')) { $configPath = $dir . '/config.php'; break; }
    }
}
if (!$configPath || !file_exists($configPath)) {
    fwrite(STDERR, "cannot find config.php (set ROTC_CONFIG_PATH, or put it beside the site folder)\n");
    exit(1);
}
require_once $configPath;
require_once $root . '/includes/mfl-api.php';
require_once $root . '/includes/weekly-recap.php'; // rotc_current_recap_week()

const ROTCHIST_EARLIEST_SEASON = 2004;  // MFL has no record of this league before 2004
const ROTCHIST_STABLE_ID_SEASON = 2017; // one MFL league id (and stable franchise ids) from here on
const ROTCHIST_REQUEST_DELAY_US = 300000;

// ---------------------------------------------------------------------------
// Args
// ---------------------------------------------------------------------------
$opts = ['all' => false, 'season' => null, 'dry' => false, 'quiet' => false];
$args = array_slice($argv, 1);
for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];
    if ($arg === '--season' && isset($args[$i + 1])) $arg = '--season=' . $args[++$i];
    if ($arg === '--all') $opts['all'] = true;
    elseif ($arg === '--dry-run') $opts['dry'] = true;
    elseif ($arg === '--quiet') $opts['quiet'] = true;
    elseif (preg_match('/^--season=(\d{4}|current)$/', $arg, $m)) $opts['season'] = $m[1];
    elseif ($arg === '--help' || $arg === '-h') { echo preg_replace('/^ \* ?/m', '', explode('*/', explode('/**', file_get_contents(__FILE__), 2)[1], 2)[0]); exit(0); }
    else { fwrite(STDERR, "unknown option: $arg (try --help)\n"); exit(2); }
}
$currentYear = (int) MFL_YEAR;
if ($opts['season'] === null || $opts['season'] === 'current') $opts['season'] = $currentYear;
$opts['season'] = (int) $opts['season'];
if (!$opts['all'] && ($opts['season'] < ROTCHIST_EARLIEST_SEASON || $opts['season'] > $currentYear)) {
    fwrite(STDERR, "--season must be between " . ROTCHIST_EARLIEST_SEASON . " and $currentYear\n");
    exit(2);
}

function rh_log(string $msg, bool $always = false): void {
    global $opts;
    if ($always || !$opts['quiet']) echo '[' . date('H:i:s') . '] ' . $msg . "\n";
}

// ---------------------------------------------------------------------------
// DB
// ---------------------------------------------------------------------------
function rh_db(): ?PDO {
    global $opts;
    if ($opts['dry']) return null;
    foreach (['HOST', 'NAME', 'USER', 'PASS'] as $k) {
        if (!defined('ROTCHIST_WRITE_DB_' . $k)) {
            fwrite(STDERR, "config.php is missing ROTCHIST_WRITE_DB_$k (see this file's header)\n");
            exit(1);
        }
    }
    $pdo = new PDO(
        'mysql:host=' . ROTCHIST_WRITE_DB_HOST . ';dbname=' . ROTCHIST_WRITE_DB_NAME . ';charset=utf8mb4',
        ROTCHIST_WRITE_DB_USER, ROTCHIST_WRITE_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec('SET NAMES utf8mb4');
    return $pdo;
}

function rh_try_exec(PDO $pdo, string $sql, array $params = []): void {
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
    } catch (PDOException $e) {
        rh_log("  WARNING: skipped cleanup ($sql): " . $e->getMessage() . ' -- grant DELETE to the write user if stale rows remain.', true);
    }
}

// ---------------------------------------------------------------------------
// MFL (public read-only exports; deliberately uncached so stat corrections land)
// ---------------------------------------------------------------------------
function rh_mfl(int $year, string $type, array $params = []): array {
    $url = "https://api.myfantasyleague.com/$year/export?" . http_build_query(array_merge(['TYPE' => $type, 'JSON' => 1], $params));
    $max = 5;
    for ($attempt = 1; $attempt <= $max; $attempt++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_USERAGENT => defined('MFL_USER_AGENT') ? MFL_USER_AGENT : 'ROTCHistoryIngest/2.0',
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        usleep(ROTCHIST_REQUEST_DELAY_US);
        if ($body !== false && $status < 400) {
            $data = json_decode($body, true);
            if (is_array($data) && !isset($data['error'])) return $data;
            $err = is_array($data) ? ('MFL error: ' . json_encode($data['error'])) : 'not JSON';
        }
        // 429 = MFL rate limit: back off for real (15s, 30s, ...), not a blip retry.
        if ($attempt < $max) sleep($status === 429 ? 15 * $attempt : 2 * $attempt);
    }
    throw new RuntimeException("MFL $type $year failed (status=$status): $err");
}

function rh_list($x): array {
    return is_array($x) ? mfl_normalize_list($x) : [];
}

// ---------------------------------------------------------------------------
// Seasons: year -> MFL league id (different id every year 2004-2016)
// ---------------------------------------------------------------------------
function rh_season_chain(): array {
    $data = rh_mfl((int) MFL_YEAR, 'league', ['L' => MFL_LEAGUE_ID]);
    $seasons = [];
    foreach (rh_list($data['league']['history']['league'] ?? null) as $row) {
        $year = (int) ($row['year'] ?? 0);
        if ($year >= ROTCHIST_EARLIEST_SEASON && preg_match('#/home/(\d+)#', (string) ($row['url'] ?? ''), $m)) {
            $seasons[$year] = ['id' => $m[1], 'host' => parse_url($row['url'], PHP_URL_HOST)];
        }
    }
    $seasons[(int) MFL_YEAR] = $seasons[(int) MFL_YEAR] ?? ['id' => (string) MFL_LEAGUE_ID, 'host' => null];
    ksort($seasons);
    return $seasons;
}

// ---------------------------------------------------------------------------
// Stable franchise identity
// ---------------------------------------------------------------------------
/**
 * rotchist_franchises.id for this season's MFL franchise: first by team name
 * (rotchist_team_names, then rotchist_franchises.current_name); if the name is
 * new (a rename after the mflhistory import), then -- from 2017 on, when MFL
 * franchise ids are stable -- by the same MFL franchise id in the most recent
 * earlier season that has a resolved identity.
 */
function rh_resolve_franchise(PDO $pdo, int $season, string $mflId, string $name): ?int {
    $st = $pdo->prepare('SELECT franchise_id FROM rotchist_team_names WHERE team_name = :n
        AND (season_start IS NULL OR season_start <= :s1) AND (season_end IS NULL OR season_end >= :s2) LIMIT 1');
    $st->execute(['n' => $name, 's1' => $season, 's2' => $season]);
    if ($r = $st->fetch()) return (int) $r['franchise_id'];

    $st = $pdo->prepare('SELECT id FROM rotchist_franchises WHERE current_name = :n LIMIT 1');
    $st->execute(['n' => $name]);
    if ($r = $st->fetch()) return (int) $r['id'];

    if ($season > ROTCHIST_STABLE_ID_SEASON) {
        $st = $pdo->prepare('SELECT franchise_id FROM rotchist_mfl_franchises WHERE mfl_franchise_id = :m
            AND season >= :from AND season < :s AND franchise_id IS NOT NULL ORDER BY season DESC LIMIT 1');
        $st->execute(['m' => $mflId, 'from' => ROTCHIST_STABLE_ID_SEASON, 's' => $season]);
        if ($r = $st->fetch()) return (int) $r['franchise_id'];
    }
    return null;
}

// ---------------------------------------------------------------------------
// One season
// ---------------------------------------------------------------------------
function rh_ingest_season(?PDO $pdo, int $season, array $info, ?int $throughWeek, bool $replace = false): array {
    $sum = ['season' => $season, 'franchises' => 0, 'unresolved' => [], 'weeks' => 0, 'games' => 0, 'player_rows' => 0, 'player_ids' => []];

    if ($pdo) {
        $pdo->prepare('INSERT INTO rotchist_mfl_seasons (season, mfl_league_id, mfl_host) VALUES (:s, :id, :h)
            ON DUPLICATE KEY UPDATE mfl_league_id = VALUES(mfl_league_id), mfl_host = COALESCE(VALUES(mfl_host), mfl_host)')
            ->execute(['s' => $season, 'id' => $info['id'], 'h' => $info['host']]);
    }

    // Franchises
    $league = rh_mfl($season, 'league', ['L' => $info['id']])['league'] ?? [];
    $divisions = [];
    foreach (rh_list($league['divisions']['division'] ?? null) as $d) $divisions[$d['id']] = $d;
    $conferences = [];
    foreach (rh_list($league['conferences']['conference'] ?? null) as $c) $conferences[$c['id']] = $c['name'];
    $fmap = [];
    $fUp = $pdo ? $pdo->prepare('INSERT INTO rotchist_mfl_franchises (season, mfl_franchise_id, franchise_name, division, conference, franchise_id)
        VALUES (:s, :m, :n, :d, :c, :f) ON DUPLICATE KEY UPDATE franchise_name = VALUES(franchise_name),
        division = VALUES(division), conference = VALUES(conference), franchise_id = COALESCE(franchise_id, VALUES(franchise_id))') : null;
    foreach (rh_list($league['franchises']['franchise'] ?? null) as $f) {
        $name = trim((string) ($f['name'] ?? ''));
        if ($name === '' || empty($f['id'])) continue;
        $div = $divisions[$f['division'] ?? ''] ?? null;
        $fid = $pdo ? rh_resolve_franchise($pdo, $season, (string) $f['id'], $name) : null;
        if ($pdo && $fid === null) $sum['unresolved'][] = "{$f['id']} $name";
        $fmap[$f['id']] = $fid;
        if ($fUp) $fUp->execute(['s' => $season, 'm' => $f['id'], 'n' => $name, 'd' => $div['name'] ?? null,
            'c' => $div ? ($conferences[$div['conference'] ?? ''] ?? null) : null, 'f' => $fid]);
        $sum['franchises']++;
    }
    if ($pdo) {
        // A stored identity wins over the name match (it may have been fixed by hand).
        $st = $pdo->prepare('SELECT mfl_franchise_id, franchise_id FROM rotchist_mfl_franchises WHERE season = :s');
        $st->execute(['s' => $season]);
        foreach ($st as $r) {
            if ($r['franchise_id'] !== null) {
                $fmap[$r['mfl_franchise_id']] = (int) $r['franchise_id'];
                $sum['unresolved'] = array_values(array_filter($sum['unresolved'], fn($u) => strpos($u, $r['mfl_franchise_id'] . ' ') !== 0));
            }
        }
    }

    // Games (team + player level)
    $weeks = rh_list(rh_mfl($season, 'weeklyResults', ['L' => $info['id'], 'W' => 'YTD'])['allWeeklyResults']['weeklyResults'] ?? null);

    // Everything MFL needs is fetched; write this season's games atomically, so a
    // failure (or a reader mid-run) never sees a half-replaced season.
    if ($pdo) {
        $pdo->beginTransaction();
        if ($replace) {
            foreach (['rotchist_mfl_player_games', 'rotchist_mfl_games', 'rotchist_mfl_standings'] as $t) {
                rh_try_exec($pdo, "DELETE FROM $t WHERE season = :s", ['s' => $season]);
            }
        }
    }
    $gUp = $pdo ? $pdo->prepare('INSERT INTO rotchist_mfl_games
            (season, week, is_playoff, franchise1_mfl_id, franchise1_id, franchise1_score, franchise1_is_home, franchise1_result,
             franchise2_mfl_id, franchise2_id, franchise2_score, franchise2_result)
        VALUES (:s, :w, :p, :f1, :f1id, :f1s, :f1h, :f1r, :f2, :f2id, :f2s, :f2r)
        ON DUPLICATE KEY UPDATE is_playoff = VALUES(is_playoff), franchise1_id = VALUES(franchise1_id),
            franchise1_score = VALUES(franchise1_score), franchise1_is_home = VALUES(franchise1_is_home),
            franchise1_result = VALUES(franchise1_result), franchise2_id = VALUES(franchise2_id),
            franchise2_score = VALUES(franchise2_score), franchise2_result = VALUES(franchise2_result)') : null;
    $gFind = $pdo ? $pdo->prepare('SELECT id FROM rotchist_mfl_games WHERE season = :s AND week = :w AND franchise1_mfl_id = :f1 AND franchise2_mfl_id = :f2') : null;
    $pUp = $pdo ? $pdo->prepare('INSERT INTO rotchist_mfl_player_games
            (game_id, season, week, is_playoff, franchise_mfl_id, franchise_id, player_id, status, should_start, score)
        VALUES (:g, :s, :w, :p, :fm, :fid, :pid, :st, :ss, :sc)
        ON DUPLICATE KEY UPDATE is_playoff = VALUES(is_playoff), franchise_id = VALUES(franchise_id), status = VALUES(status),
            should_start = VALUES(should_start), score = VALUES(score)') : null;

    $loadedWeeks = [];
    foreach ($weeks as $wk) {
        $week = (int) ($wk['week'] ?? 0);
        if ($week < 1 || ($throughWeek !== null && $week > $throughWeek)) continue;
        $weekGames = 0;
        foreach (rh_list($wk['matchup'] ?? null) as $mu) {
            $sides = rh_list($mu['franchise'] ?? null);
            if (count($sides) !== 2) continue;
            [$a, $b] = $sides;
            $as = is_numeric($a['score'] ?? null) ? (float) $a['score'] : null;
            $bs = is_numeric($b['score'] ?? null) ? (float) $b['score'] : null;
            // Unplayed matchups report 0.00-0.00 (sometimes with a "T"); no real game ends that way.
            if (!(($as ?? 0) > 0 || ($bs ?? 0) > 0)) continue;
            $playoff = ((string) ($mu['regularSeason'] ?? '1')) === '0' ? 1 : 0;
            $res = fn($s) => in_array($s['result'] ?? null, ['W', 'L', 'T'], true) ? $s['result'] : null;
            $weekGames++;
            foreach ([$a, $b] as $side) {
                foreach (rh_list($side['player'] ?? null) as $p) {
                    if (!empty($p['id'])) $sum['player_ids'][(string) $p['id']] = $season;
                }
            }
            if (!$pdo) { $sum['games']++; continue; }

            $gUp->execute(['s' => $season, 'w' => $week, 'p' => $playoff,
                'f1' => $a['id'], 'f1id' => $fmap[$a['id']] ?? null, 'f1s' => $as, 'f1h' => isset($a['isHome']) ? (int) $a['isHome'] : null, 'f1r' => $res($a),
                'f2' => $b['id'], 'f2id' => $fmap[$b['id']] ?? null, 'f2s' => $bs, 'f2r' => $res($b)]);
            $gFind->execute(['s' => $season, 'w' => $week, 'f1' => $a['id'], 'f2' => $b['id']]);
            $gameId = (int) ($gFind->fetchColumn() ?: 0);
            if (!$gameId) { rh_log("  WARNING: no game id for $season wk $week {$a['id']}-{$b['id']}", true); continue; }
            $sum['games']++;
            foreach ([$a, $b] as $side) {
                foreach (rh_list($side['player'] ?? null) as $p) {
                    if (empty($p['id']) || !is_numeric($p['score'] ?? null)) continue;
                    $pUp->execute(['g' => $gameId, 's' => $season, 'w' => $week, 'p' => $playoff, 'fm' => $side['id'],
                        'fid' => $fmap[$side['id']] ?? null, 'pid' => $p['id'],
                        'st' => ($p['status'] ?? '') === 'starter' ? 'starter' : 'nonstarter',
                        'ss' => isset($p['shouldStart']) ? (int) $p['shouldStart'] : null, 'sc' => $p['score']]);
                    $sum['player_rows']++;
                }
            }
        }
        if ($weekGames) $loadedWeeks[] = $week;
    }
    $sum['weeks'] = count($loadedWeeks);
    $sum['last_week'] = $loadedWeeks ? max($loadedWeeks) : null;

    if ($pdo) {
        // Unplayed 0-0 placeholders (from older imports) never belong in the log.
        rh_try_exec($pdo, 'DELETE FROM rotchist_mfl_games WHERE season = :s
            AND COALESCE(franchise1_score, 0) = 0 AND COALESCE(franchise2_score, 0) = 0', ['s' => $season]);
    }
    if ($pdo && $throughWeek !== null) {
        // A partial week stored by an older run. Only ever the ONE week right after
        // the cutoff: if MFL's NFL schedule came back incomplete, the cutoff could be
        // too low, and completed weeks must never be deleted because of that.
        $st = $pdo->prepare('SELECT MAX(week) FROM rotchist_mfl_games WHERE season = :s');
        $st->execute(['s' => $season]);
        $maxStored = (int) $st->fetchColumn();
        if ($maxStored === $throughWeek + 1) {
            foreach (['rotchist_mfl_player_games', 'rotchist_mfl_games'] as $t) {
                rh_try_exec($pdo, "DELETE FROM $t WHERE season = :s AND week = :w", ['s' => $season, 'w' => $maxStored]);
            }
        } elseif ($maxStored > $throughWeek + 1) {
            rh_log("  WARNING: $season has weeks stored through $maxStored but only $throughWeek look complete; left them alone", true);
        }
    }

    // Standings (regular season, computed from the game log)
    if ($pdo) {
        $rec = [];
        $st = $pdo->prepare('SELECT mfl_franchise_id, franchise_id, division, conference FROM rotchist_mfl_franchises WHERE season = :s');
        $st->execute(['s' => $season]);
        foreach ($st as $f) $rec[$f['mfl_franchise_id']] = $f + ['w' => 0, 'l' => 0, 't' => 0, 'pf' => 0.0, 'pa' => 0.0];
        $st = $pdo->prepare('SELECT * FROM rotchist_mfl_games WHERE season = :s AND is_playoff = 0 AND week <= :w');
        $st->execute(['s' => $season, 'w' => $throughWeek ?? 99]);
        foreach ($st as $g) {
            foreach ([['franchise1', 'franchise2'], ['franchise2', 'franchise1']] as [$me, $op]) {
                $id = $g[$me . '_mfl_id'];
                if (!isset($rec[$id])) continue;
                $r = $g[$me . '_result'];
                if ($r === 'W') $rec[$id]['w']++; elseif ($r === 'L') $rec[$id]['l']++; elseif ($r === 'T') $rec[$id]['t']++;
                $rec[$id]['pf'] += (float) $g[$me . '_score'];
                $rec[$id]['pa'] += (float) $g[$op . '_score'];
            }
        }
        $sUp = $pdo->prepare('INSERT INTO rotchist_mfl_standings (season, franchise_mfl_id, franchise_id, division, conference, wins, losses, ties, pf, pa)
            VALUES (:s, :m, :f, :d, :c, :w, :l, :t, :pf, :pa) ON DUPLICATE KEY UPDATE franchise_id = VALUES(franchise_id),
            division = VALUES(division), conference = VALUES(conference), wins = VALUES(wins), losses = VALUES(losses),
            ties = VALUES(ties), pf = VALUES(pf), pa = VALUES(pa)');
        foreach ($rec as $m => $r) {
            $sUp->execute(['s' => $season, 'm' => $m, 'f' => $r['franchise_id'], 'd' => $r['division'], 'c' => $r['conference'],
                'w' => $r['w'], 'l' => $r['l'], 't' => $r['t'], 'pf' => round($r['pf'], 2), 'pa' => round($r['pa'], 2)]);
        }
    }
    if ($pdo) $pdo->commit();
    return $sum;
}

/**
 * Add/refresh name, position and NFL team for the given players (id => last
 * season seen). MFL's player list for a year holds only that year's players,
 * so anyone not in the current list (retired) is looked up in the list for
 * the last season they played.
 */
function rh_ingest_players(?PDO $pdo, array $ids, bool $all): int {
    if (!$pdo) return count($ids);
    $players = [];
    if ($all) {
        // The current full list only covers players on a ROTC roster THIS
        // season. Everyone else is looked up in the last season they played
        // here: that keeps their playing position. (MFL relabels players who
        // became NFL head coaches as "Coach" -- DeMeco Ryans, Mike Vrabel --
        // and retired players are missing from later lists entirely.)
        $current = rh_list(rh_mfl((int) MFL_YEAR, 'players', ['DETAILS' => 1])['players']['player'] ?? null);
        foreach ($current as $p) {
            $pid = (string) ($p['id'] ?? '');
            if (isset($ids[$pid]) && (int) $ids[$pid] >= (int) MFL_YEAR) { $players[] = $p; unset($ids[$pid]); }
        }
    }
    $byYear = [];
    foreach ($ids as $pid => $yr) $byYear[(int) $yr][] = (string) $pid;
    foreach ($byYear as $yr => $list) {
        foreach (array_chunk($list, 150) as $chunk) {
            $players = array_merge($players, rh_list(rh_mfl($yr, 'players', ['PLAYERS' => implode(',', $chunk)])['players']['player'] ?? null));
        }
    }
    $up = $pdo->prepare('INSERT INTO rotchist_mfl_players (id, name, position, nfl_team) VALUES (:id, :n, :p, :t)
        ON DUPLICATE KEY UPDATE name = VALUES(name), position = VALUES(position), nfl_team = VALUES(nfl_team)');
    $n = 0;
    foreach ($players as $p) {
        if (empty($p['id']) || empty($p['name'])) continue;
        $up->execute(['id' => $p['id'], 'n' => $p['name'], 'p' => $p['position'] ?? null, 't' => $p['team'] ?? null]);
        $n++;
    }
    return $n;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------
try {
    $pdo = rh_db();
    $chain = rh_season_chain();
    $targets = $opts['all'] ? array_keys($chain) : [$opts['season']];


    $playerIds = [];
    $lines = [];
    foreach ($targets as $season) {
        if (!isset($chain[$season])) { rh_log("no MFL league found for $season, skipping", true); continue; }
        $through = null;
        if ($season === $currentYear) {
            $cw = rotc_current_recap_week($season);
            $through = $cw ? (int) $cw['week'] : 0;
            rh_log("$season: loading completed weeks 1-$through");
            if ($through === 0) rh_log("$season: no completed weeks yet; refreshing franchises only");
        } else {
            rh_log("$season: loading full season (league {$chain[$season]['id']})");
        }
        $s = rh_ingest_season($pdo, $season, $chain[$season], $through, $opts['all']);
        foreach ($s['player_ids'] as $pid => $yr) $playerIds[$pid] = $yr; // latest season wins
        $lines[] = sprintf('%d: %d games over %d weeks (through week %s), %d franchises, %d player rows%s',
            $season, $s['games'], $s['weeks'], $s['last_week'] ?? '-', $s['franchises'], $s['player_rows'],
            $s['unresolved'] ? '; UNMATCHED franchises (not linked to team history): ' . implode(', ', $s['unresolved']) : '');
    }
    $nPlayers = rh_ingest_players($pdo, $playerIds, $opts['all']);

    rh_log(($opts['dry'] ? 'DRY RUN (no DB writes). ' : '') . 'Done.', true);
    foreach ($lines as $l) rh_log('  ' . $l, true);
    rh_log("  players refreshed: $nPlayers", true);
    rh_log('  Historical Stats picks this up within an hour (page cache).', true);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'FATAL: ' . $e->getMessage() . "\n");
    exit(1);
}
