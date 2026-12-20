<?php
/**
 * history/index.php
 * League history "Records Hub" — Single Game / Season / Career / Postseason /
 * Milestones / Player records, all computed live from the rotchist_mfl_*
 * tables (game log sourced directly from the MFL API — see
 * rotchist_mfl_ingest.php), not from a static leaderboard snapshot. Re-run
 * the ingestion after new games are played and every table below reflects
 * it automatically, no separate "refresh the records" step.
 *
 * Covers 2004 to the current season's last completed week (MFL has no
 * record of this league's first season, 2003 -- see
 * sql/rotchist_mfl_schema.sql). tools/rotchist_mfl_ingest.php keeps the
 * current season up to date weekly (cron: tools/weekly_history_update.sh). Career totals below are therefore a floor,
 * not the true all-time number, for any franchise that played in 2003; the
 * older rotchist_ tables (from mflhistory.com) still have 2003-2025
 * coverage if that gap matters for a given report later.
 */

$page_title = 'League History — Return of the Champions';
$current_tab = 'main';

include __DIR__ . '/../templates/header.php';

// Was missing entirely until 2026-07-18 -- this page never actually
// loaded config.php, so the ROTCHIST_READ_DB_* constants rotchist_db()
// needs (see includes/rotchist-db.php) were never defined here, meaning
// $db was always null regardless of whether config.php itself had them.
$configPath = getenv('ROTC_CONFIG_PATH') ?: (dirname($_SERVER['DOCUMENT_ROOT']) . '/config.php');
if (file_exists($configPath)) require_once $configPath;

require_once __DIR__ . '/../includes/rotchist-db.php';
$db = rotchist_db();

/** Render a simple ranked table. $rows are assoc arrays; $cols is [key => label]. */
function rotchist_table(array $cols, array $rows, string $emptyMsg = 'No data yet.', ?int $highlightSeason = null, array $links = []): void {
    if (!$rows) {
        echo '<p>' . htmlspecialchars($emptyMsg) . '</p>';
        return;
    }
    echo '<div style="overflow-x:auto;"><table class="data-table"><thead><tr>';
    foreach ($cols as $label) echo '<th>' . htmlspecialchars($label) . '</th>';
    echo '</tr></thead><tbody>';
    $keys = array_keys($cols);
    // Player tables (anything with a $links column) get the active/retired
    // flair. The set is computed at render time, never stored in the boards
    // cache, so it stays current. Null (MFL unknown) means no flair at all.
    $playerIdKey = $links ? (string) reset($links) : null;
    $activeSet = $playerIdKey !== null ? rotc_active_player_set() : null;
    foreach ($rows as $i => $row) {
        $isLatest = $highlightSeason !== null && isset($row['season']) && (int) $row['season'] === $highlightSeason;
        $pid = ($activeSet !== null && isset($row[$playerIdKey]) && $row[$playerIdKey] !== '') ? (string) $row[$playerIdKey] : null;
        $isActivePlayer = $pid !== null && isset($activeSet[$pid]);
        $isRetiredPlayer = $pid !== null && !$isActivePlayer;
        $rowClass = ($i % 2 === 0 ? 'odd' : 'even') . ($isLatest ? ' rotc-history-row-latest' : '') . ($isActivePlayer ? ' rotc-player-active' : '')
            . (!empty($row['_row_class']) ? ' ' . $row['_row_class'] : '');
        echo '<tr class="' . $rowClass . '">';
        foreach ($keys as $j => $key) {
            $val = htmlspecialchars((string) ($row[$key] ?? ''));
            // $links: column key => row key holding a player id; renders the
            // cell as a link to that player's lookup on this page.
            if (isset($links[$key]) && !empty($row[$links[$key]])) {
                $val = '<a href="?player=' . rawurlencode((string) $row[$links[$key]]) . '#hist-players">' . $val . '</a>';
                // Retired pill sits beside the name, outside the link.
                if ($isRetiredPlayer) $val .= ' <span class="rotc-ret-pill" title="Retired">RET</span>';
            }
            if ($isLatest && $j === 0) {
                $val = '<span class="rotc-history-crown" title="Set in ' . (int) $highlightSeason . '">👑</span> ' . $val;
            }
            // _lead_html: trusted markup built by this page (title trophies).
            if ($j === 0 && !empty($row['_lead_html'])) $val = $row['_lead_html'] . $val;
            echo '<td>' . $val . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

/**
 * Set of MFL player ids that are still in the NFL, keyed by id; null when that
 * can't be known (MFL_YEAR undefined, or the fetch failed or came back empty).
 *
 * MFL's full TYPE=players list for the current season is meant to hold only
 * current NFL players, so "in this set" means active. Callers must treat null
 * as "show no flair", never as "everyone is retired". Fetched once per request
 * and cached on disk for a day.
 *
 * One exception, found against live data: MFL keeps some retirees on the list
 * with team "FA" (Tom Brady is listed that way for 2026). A player on team
 * "FA" therefore counts as active only if they were on a ROTC roster in the
 * latest season played; a player on a real NFL team counts by presence alone.
 */
function rotc_active_player_set(): ?array {
    global $db, $recentSeason;
    static $set = false;
    if ($set !== false) return $set;
    $set = null;
    if (!defined('MFL_YEAR') || !$db) return $set;
    try {
        require_once __DIR__ . '/../includes/mfl-api.php';
        // The finished id set is cached for an hour (it costs ~25ms to
        // rebuild: JSON decode plus the FA query). Only a non-empty set is
        // ever stored, so a failed MFL fetch is retried on the next request.
        $cacheKey = 'history-active-players-' . (int) MFL_YEAR . '-' . (int) $recentSeason;
        $cached = rotc_derived_cache_get($cacheKey, 3600);
        if (is_array($cached) && $cached) return $set = $cached;
        // Reject a well-formed but empty list: caching that would mark everyone retired.
        $raw = mfl_cached_get_year('players', (int) MFL_YEAR, 86400, [], false,
            fn($d) => !empty($d['players']['player']));
        $ids = []; $freeAgents = [];
        foreach (mfl_normalize_list($raw['players']['player'] ?? null) as $p) {
            if (empty($p['id'])) continue;
            // MFL relabels ex-players who became NFL head coaches (Ryans,
            // Vrabel, Glenn) as position "Coach" on a real team: not active.
            if (strcasecmp((string) ($p['position'] ?? ''), 'Coach') === 0) continue;
            $ids[(string) $p['id']] = true;
            if (($p['team'] ?? '') === 'FA') $freeAgents[] = (string) $p['id'];
        }
        if ($ids && $freeAgents && $recentSeason) {
            $ph = implode(',', array_fill(0, count($freeAgents), '?'));
            $st = $db->prepare("SELECT player_id, MAX(season) FROM rotchist_mfl_player_games WHERE player_id IN ($ph) GROUP BY player_id");
            $st->execute($freeAgents);
            $lastSeen = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($freeAgents as $fid) {
                if (!isset($lastSeen[$fid]) || (int) $lastSeen[$fid] < (int) $recentSeason) unset($ids[$fid]);
            }
        }
        if ($ids) { $set = $ids; rotc_derived_cache_set($cacheKey, $ids); }
    } catch (Throwable $e) {
        error_log('history active players: ' . $e->getMessage());
    }
    return $set;
}

/** MFL stores players as "Last, First" (defenses as "Bills, Buffalo"); show "First Last". */
function rotc_player_display(string $name): string {
    if (strpos($name, ', ') === false) return $name;
    [$last, $first] = explode(', ', $name, 2);
    return trim($first . ' ' . $last);
}

/** Flip player names and build a "2018–2026" span column, in place. */
function rotc_player_rows(array $rows): array {
    foreach ($rows as &$r) {
        if (isset($r['player_name'])) $r['player_name'] = rotc_player_display((string) $r['player_name']);
        if (isset($r['first_season'], $r['last_season'])) {
            $r['span'] = $r['first_season'] === $r['last_season'] ? (string) $r['first_season'] : $r['first_season'] . '–' . $r['last_season'];
        }
        if (isset($r['is_playoff']) && isset($r['week'])) $r['week'] = $r['week'] . ((int) $r['is_playoff'] ? ' (P)' : '');
    }
    return $rows;
}

// Shared FROM/JOIN for player queries. Team = the franchise's stable identity
// (current name), so a player's games for a franchise group together across
// that franchise's renames.
// Doubleheader weeks: a team plays TWO opponents with one lineup, so
// rotchist_mfl_player_games holds the same player-week twice (once per
// game). Player stats must count it once, hence the per-week collapse.
function rotc_pg_weeks_sql(string $where = ''): string {
    // $where filters INSIDE the grouping (e.g. one player), so MySQL uses
    // idx_player instead of collapsing all 22 seasons first.
    return "(
    SELECT season, week, MAX(is_playoff) AS is_playoff, franchise_mfl_id, MAX(franchise_id) AS franchise_id,
           player_id, CASE WHEN SUM(status = 'starter') > 0 THEN 'starter' ELSE 'nonstarter' END AS status, MAX(score) AS score
    FROM rotchist_mfl_player_games
    " . ($where !== '' ? "WHERE $where" : '') . "
    GROUP BY season, week, franchise_mfl_id, player_id
)";
}
define('ROTC_PG_WEEKS', rotc_pg_weeks_sql());
const ROTC_PG_TEAM = "COALESCE(rf.current_name, mf.franchise_name, 'Unknown')";
const ROTC_PG_FROM = "
    FROM " . ROTC_PG_WEEKS . " pg
    JOIN rotchist_mfl_players p ON p.id = pg.player_id
    LEFT JOIN rotchist_franchises rf ON rf.id = pg.franchise_id
    LEFT JOIN rotchist_mfl_franchises mf ON mf.season = pg.season AND mf.mfl_franchise_id = pg.franchise_mfl_id
";

/**
 * Every Player Records leaderboard, for all positions and each position.
 * Starter points only: what a player actually put on the scoreboard.
 *
 * Built from ONE de-duplicated aggregate (player x season x team) sliced in
 * PHP: the doubleheader collapse (ROTC_PG_WEEKS) costs ~1s per query, so
 * running it once per board per position took a minute cold.
 */
function rotc_player_all_boards(PDO $db): array {
    $t = ROTC_PG_TEAM; $from = ROTC_PG_FROM;
    $rows = $db->query("
        SELECT pg.player_id, p.name AS player_name, p.position, pg.season, $t AS fantasy_team,
               COUNT(*) AS starts, SUM(pg.score) AS points, MAX(pg.score) AS best
        $from WHERE pg.status = 'starter'
        GROUP BY pg.player_id, p.name, p.position, pg.season, $t
    ")->fetchAll();

    $career = []; $withTeam = []; $season = []; $posStarts = [];
    foreach ($rows as $r) {
        $pid = (string) $r['player_id']; $yr = (int) $r['season']; $team = (string) $r['fantasy_team'];
        $pos = (string) ($r['position'] ?? '');
        $st = (int) $r['starts']; $pts = (float) $r['points']; $best = (float) $r['best'];
        $base = ['player_id' => $pid, 'player_name' => $r['player_name'], 'position' => $pos];
        $c = &$career[$pid];
        if ($c === null) $c = $base + ['first_season' => $yr, 'last_season' => $yr, 'team_set' => [], 'starts' => 0, 'points' => 0.0, 'best' => $best];
        $c['first_season'] = min($c['first_season'], $yr); $c['last_season'] = max($c['last_season'], $yr);
        $c['team_set'][$team] = true; $c['starts'] += $st; $c['points'] += $pts; $c['best'] = max($c['best'], $best);
        unset($c);
        $w = &$withTeam[$pid . '|' . $team];
        if ($w === null) $w = $base + ['fantasy_team' => $team, 'first_season' => $yr, 'last_season' => $yr, 'starts' => 0, 'points' => 0.0];
        $w['first_season'] = min($w['first_season'], $yr); $w['last_season'] = max($w['last_season'], $yr);
        $w['starts'] += $st; $w['points'] += $pts;
        unset($w);
        $sn = &$season[$pid . '|' . $yr];
        if ($sn === null) $sn = ['season' => $yr] + $base + ['team_set' => [], 'starts' => 0, 'points' => 0.0];
        $sn['team_set'][$team] = true; $sn['starts'] += $st; $sn['points'] += $pts;
        unset($sn);
        if ($pos !== '') $posStarts[$pos] = ($posStarts[$pos] ?? 0) + $st;
    }
    $fmt = fn(float $x): string => number_format($x, 2, '.', '');
    $finish = function (array $r) use ($fmt): array {
        if (isset($r['team_set'])) {
            $names = array_keys($r['team_set']); sort($names);
            if (array_key_exists('season', $r)) $r['fantasy_team'] = implode(' / ', $names); else $r['teams'] = count($names);
            unset($r['team_set']);
        }
        $r['avg'] = $r['starts'] ? $fmt($r['points'] / $r['starts']) : null;
        $r['points'] = $fmt($r['points']);
        if (isset($r['best'])) $r['best'] = $fmt($r['best']);
        return $r;
    };
    $top = function (array $list, ?string $pos, callable $cmp, int $n = 25, ?callable $keep = null) use ($finish): array {
        if ($pos !== null) $list = array_filter($list, fn($r) => $r['position'] === $pos);
        if ($keep) $list = array_filter($list, $keep);
        usort($list, $cmp);
        return rotc_player_rows(array_map($finish, array_slice($list, 0, $n)));
    };
    $byPts = fn($a, $b) => $b['points'] <=> $a['points'];
    $byAvg = fn($a, $b) => ($b['points'] / $b['starts']) <=> ($a['points'] / $a['starts']);

    // Positions with a real body of starts, in roster order (others after).
    $posOrder = ['QB', 'RB', 'WR', 'TE', 'PK', 'Def'];
    $positions = array_keys(array_filter($posStarts, fn($n) => $n >= 50));
    usort($positions, function ($a, $b) use ($posOrder, $posStarts) {
        $ia = array_search($a, $posOrder, true); $ib = array_search($b, $posOrder, true);
        if ($ia !== false || $ib !== false) return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
        return $posStarts[$b] <=> $posStarts[$a];
    });

    // Single games: cheap ORDER BY ... LIMIT on the raw table, over-fetched
    // and de-duplicated here (a doubleheader repeats a player-week at most
    // twice, so 60 raw rows always hold 25+ distinct ones).
    $gameSql = "
        SELECT pg.season, pg.week, pg.is_playoff, pg.franchise_mfl_id, p.id AS player_id, p.name AS player_name, p.position,
               $t AS fantasy_team, pg.score
        FROM rotchist_mfl_player_games pg
        JOIN rotchist_mfl_players p ON p.id = pg.player_id
        LEFT JOIN rotchist_franchises rf ON rf.id = pg.franchise_id
        LEFT JOIN rotchist_mfl_franchises mf ON mf.season = pg.season AND mf.mfl_franchise_id = pg.franchise_mfl_id
        WHERE pg.status = :status %s
        ORDER BY pg.score DESC LIMIT 60";
    $games = function (string $status, ?string $pos, int $n) use ($db, $gameSql): array {
        $st = $db->prepare(sprintf($gameSql, $pos === null ? '' : 'AND p.position = :pos'));
        $st->execute($pos === null ? ['status' => $status] : ['status' => $status, 'pos' => $pos]);
        $seen = []; $out = [];
        foreach ($st->fetchAll() as $r) {
            $k = $r['season'] . '|' . $r['week'] . '|' . $r['franchise_mfl_id'] . '|' . $r['player_id'];
            if (isset($seen[$k])) continue;
            $seen[$k] = true; $out[] = $r;
            if (count($out) >= $n) break;
        }
        return rotc_player_rows($out);
    };

    $boards = [];
    foreach (array_merge([null], $positions) as $pos) {
        $boards[$pos ?? 'ALL'] = [
            'career'     => $top($career, $pos, $byPts),
            'career_avg' => $top($career, $pos, $byAvg, 25, fn($r) => $r['starts'] >= 30),
            'with_team'  => $top($withTeam, $pos, $byPts),
            'season'     => $top($season, $pos, $byPts),
            'game'       => $games('starter', $pos, 25),
            'bench'      => $games('nonstarter', $pos, 15),
        ];
    }
    return ['positions' => $positions, 'boards' => $boards];
}

/**
 * Championship rosters: every player on the champion's roster for the title
 * game, started or benched. The champion comes from the Hall of Fame list
 * (MFL brackets 2017+, the league's champions page before that); the title
 * game is the champion's last playoff game that season, and it must be a
 * win, so a bad name match can never pin a title on the wrong roster.
 * 2004+ only: MFL holds no rosters for 1999-2003.
 *
 * Returns ['titles' => [season => ['team', 'week', 'mfl_id']],
 *          'players' => [player_id => [season => ['team', 'week', 'mfl_id', 'started']]],
 *          'meta' => [player_id => ['player_name', 'position']]]
 */
function rotc_championship_rosters(PDO $db): array {
    static $memo = null;
    if ($memo !== null) return $memo;
    $empty = ['titles' => [], 'players' => [], 'meta' => []];
    if (!defined('MFL_YEAR') || !defined('MFL_LEAGUE_ID')) return $memo = $empty;
    try {
        require_once __DIR__ . '/../includes/mfl-api.php';
        require_once __DIR__ . '/../includes/hall-of-fame.php';
        $cacheKey = 'history-champ-rosters-v1-' . MFL_LEAGUE_ID;
        $cached = empty($_GET['refresh']) ? rotc_derived_cache_get($cacheKey, 21600) : null;
        if (is_array($cached) && isset($cached['titles'])) return $memo = $cached;

        // That season's own team name first; the franchise's current name
        // only if no team carried that name then.
        $bySeasonName = $db->prepare("SELECT DISTINCT mfl_franchise_id FROM rotchist_mfl_franchises
            WHERE season = :s AND LOWER(TRIM(franchise_name)) = :n");
        $byCurrentName = $db->prepare("SELECT DISTINCT mf.mfl_franchise_id FROM rotchist_mfl_franchises mf
            JOIN rotchist_franchises rf ON rf.id = mf.franchise_id
            WHERE mf.season = :s AND LOWER(TRIM(rf.current_name)) = :n");
        $lastGame = $db->prepare("
            SELECT week, CASE WHEN franchise1_mfl_id = :m1 THEN franchise1_result ELSE franchise2_result END AS result
            FROM rotchist_mfl_games
            WHERE season = :s AND is_playoff = 1 AND (franchise1_mfl_id = :m2 OR franchise2_mfl_id = :m3)
            ORDER BY week DESC LIMIT 1");
        $t = ROTC_PG_TEAM;
        $roster = $db->prepare("
            SELECT pg.player_id, p.name AS player_name, p.position, MAX($t) AS fantasy_team,
                   MAX(CASE WHEN pg.status = 'starter' THEN 1 ELSE 0 END) AS started
            FROM rotchist_mfl_player_games pg
            JOIN rotchist_mfl_players p ON p.id = pg.player_id
            LEFT JOIN rotchist_franchises rf ON rf.id = pg.franchise_id
            LEFT JOIN rotchist_mfl_franchises mf ON mf.season = pg.season AND mf.mfl_franchise_id = pg.franchise_mfl_id
            WHERE pg.season = :s AND pg.week = :w AND pg.franchise_mfl_id = :m
            GROUP BY pg.player_id, p.name, p.position");

        $out = $empty;
        foreach (rotc_hall_of_fame_champions(2004, (int) MFL_YEAR) as $c) {
            $yr = (int) $c['year'];
            $mflId = $c['championId'] ?? null;
            if ($mflId === null) {
                $n = strtolower(trim((string) ($c['championName'] ?? '')));
                $bySeasonName->execute(['s' => $yr, 'n' => $n]);
                $ids = $bySeasonName->fetchAll(PDO::FETCH_COLUMN);
                if (!$ids) {
                    $byCurrentName->execute(['s' => $yr, 'n' => $n]);
                    $ids = $byCurrentName->fetchAll(PDO::FETCH_COLUMN);
                }
                if (count($ids) !== 1) { error_log("champ rosters: $yr '" . $c['championName'] . "' matched " . count($ids) . ' franchises'); continue; }
                $mflId = (string) $ids[0];
            }
            $lastGame->execute(['s' => $yr, 'm1' => $mflId, 'm2' => $mflId, 'm3' => $mflId]);
            $g = $lastGame->fetch();
            if (!$g || $g['result'] !== 'W') { error_log("champ rosters: $yr $mflId has no won title game"); continue; }
            $wk = (int) $g['week'];
            $roster->execute(['s' => $yr, 'w' => $wk, 'm' => $mflId]);
            $team = null;
            foreach ($roster->fetchAll() as $r) {
                $pid = (string) $r['player_id'];
                $team = (string) $r['fantasy_team'];
                $out['players'][$pid][$yr] = ['team' => $team, 'week' => $wk, 'mfl_id' => (string) $mflId, 'started' => (bool) $r['started']];
                $out['meta'][$pid] = ['player_name' => $r['player_name'], 'position' => (string) ($r['position'] ?? '')];
            }
            if ($team !== null) $out['titles'][$yr] = ['team' => $team, 'week' => $wk, 'mfl_id' => (string) $mflId];
        }
        // Cache only a complete set: a season missing because MFL was down
        // (rate limit) must be retried, not remembered for hours.
        $missing = array_diff(range(2004, (int) MFL_YEAR - 1), array_keys($out['titles']));
        if ($missing) error_log('champ rosters: no title roster for ' . implode(',', $missing));
        else rotc_derived_cache_set($cacheKey, $out);
        return $memo = $out;
    } catch (Throwable $e) {
        error_log('champ rosters: ' . $e->getMessage());
        return $memo = $empty;
    }
}

/**
 * "Most Championship Rosters" board for each position key the other boards
 * use ('ALL', 'QB', ...). Most titles first; ties go to more title-game
 * starts, then the most recent title.
 */
function rotc_championship_board(array $champ, array $positionKeys, int $n = 25): array {
    $list = [];
    foreach ($champ['players'] as $pid => $seasons) {
        ksort($seasons);
        $m = $champ['meta'][$pid];
        $list[] = ['player_id' => (string) $pid, 'player_name' => $m['player_name'], 'position' => $m['position'],
            'titles' => count($seasons), 'started' => count(array_filter($seasons, fn($x) => $x['started'])),
            'last' => max(array_keys($seasons)), 'seasons' => $seasons];
    }
    usort($list, fn($a, $b) => [$b['titles'], $b['started'], $b['last']] <=> [$a['titles'], $a['started'], $a['last']]);
    $boards = [];
    foreach ($positionKeys as $pos) {
        $rows = $pos === 'ALL' ? $list : array_values(array_filter($list, fn($r) => $r['position'] === $pos));
        $rows = rotc_player_rows(array_slice($rows, 0, $n));
        // Competition rank on title count: 4, 4, 3 -> 1, 1, 3.
        foreach ($rows as $i => &$r) $r['rank'] = ($i > 0 && $rows[$i - 1]['titles'] === $r['titles']) ? $rows[$i - 1]['rank'] : $i + 1;
        unset($r);
        $boards[$pos] = $rows;
    }
    return $boards;
}

/** Small gold trophy. Solid = started the title game; outline = on the bench. */
function rotc_trophy_svg(int $px = 14, bool $solid = true): string {
    $fill = $solid ? 'currentColor' : 'none';
    return '<svg class="rotc-trophy" width="' . $px . '" height="' . $px . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
        . '<path d="M7 3h10v5a5 5 0 0 1-10 0V3z" fill="' . $fill . '" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>'
        . '<path d="M7 5H4v1.5A3.5 3.5 0 0 0 7.5 10M17 5h3v1.5A3.5 3.5 0 0 1 16.5 10" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>'
        . '<path d="M12 13v4M8 21h8M9.5 17h5l.5 4h-6z" fill="' . $fill . '" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>';
}

/** Tooltip text for one title, e.g. "2007 champion · Angels of Harlem · started the final". */
function rotc_title_tip(int $yr, array $t): string {
    return $yr . ' champion · ' . $t['team'] . ' · ' . ($t['started'] ? 'started the final' : 'on the bench for the final');
}

/**
 * One player's ROTC history from their weekly rows (oldest first, one row
 * per team-week): career line, STINTS (a new row every time the player
 * changes team, so two separate spells with one franchise stay separate),
 * seasons, best games. Stints and seasons come back newest first.
 * $titles: this player's championship rosters (season => [week, mfl_id, ...]
 * from rotc_championship_rosters()); the stint holding that title-game week
 * gets it in 'titles'.
 */
function rotc_player_profile(array $weeks, array $titles = []): array {
    $fmt = fn(float $x): string => number_format($x, 2, '.', '');
    $blank = fn(): array => ['weeks' => 0, 'starts' => 0, 'points' => 0.0, 'best' => null, 'bench_points' => 0.0];
    $add = function (array &$a, array $w): void {
        $a['weeks']++;
        if ($w['status'] === 'starter') {
            $a['starts']++; $a['points'] += (float) $w['score'];
            $a['best'] = $a['best'] === null ? (float) $w['score'] : max($a['best'], (float) $w['score']);
        } else {
            $a['bench_points'] += (float) $w['score'];
        }
    };
    $done = function (array $a) use ($fmt): array {
        $a['avg'] = $a['starts'] ? $fmt($a['points'] / $a['starts']) : null;
        $a['points'] = $fmt($a['points']); $a['bench_points'] = $fmt($a['bench_points']);
        $a['best'] = $a['best'] === null ? null : $fmt($a['best']);
        return $a;
    };
    if (!$weeks) return ['career' => null, 'by_team' => [], 'by_season' => [], 'best_games' => []];

    $career = $blank(); $teams = []; $stints = []; $seasons = []; $cur = null;
    foreach ($weeks as $w) {
        $team = (string) $w['fantasy_team']; $yr = (int) $w['season']; $wk = (int) $w['week'];
        $add($career, $w); $teams[$team] = true;
        if ($cur === null || $cur['fantasy_team'] !== $team) {
            if ($cur !== null) $stints[] = $cur;
            $cur = ['fantasy_team' => $team, 's_yr' => $yr, 's_wk' => $wk, 'titles' => []] + $blank();
        }
        $cur['e_yr'] = $yr; $cur['e_wk'] = $wk;
        $add($cur, $w);
        $tt = $titles[$yr] ?? null;
        if ($tt && $tt['week'] === $wk && (string) ($w['franchise_mfl_id'] ?? '') === $tt['mfl_id']) $cur['titles'][$yr] = $tt;
        if (!isset($seasons[$yr])) $seasons[$yr] = ['season' => $yr, 'team_list' => []] + $blank();
        $seasons[$yr]['team_list'][$team] = true;
        $add($seasons[$yr], $w);
    }
    $stints[] = $cur;

    $first = (int) $weeks[0]['season']; $last = (int) end($weeks)['season'];
    $career = $done($career) + ['first_season' => $first, 'last_season' => $last, 'teams' => count($teams),
        'span' => $first === $last ? (string) $first : $first . '–' . $last];

    $byTeam = [];
    foreach (array_reverse($stints) as $x) {
        $x['span'] = $x['s_yr'] === $x['e_yr']
            ? $x['s_yr'] . ' · wk ' . $x['s_wk'] . ($x['e_wk'] !== $x['s_wk'] ? '–' . $x['e_wk'] : '')
            : $x['s_yr'] . ' wk ' . $x['s_wk'] . ' – ' . $x['e_yr'] . ' wk ' . $x['e_wk'];
        $byTeam[] = $done($x);
    }
    $bySeason = [];
    krsort($seasons);
    foreach ($seasons as $x) {
        $x['fantasy_team'] = implode(' / ', array_keys($x['team_list'])); // order joined
        unset($x['team_list']);
        $bySeason[] = $done($x);
    }
    $starts = array_values(array_filter($weeks, fn($w) => $w['status'] === 'starter'));
    usort($starts, fn($a, $b) => (float) $b['score'] <=> (float) $a['score']);
    $best = rotc_player_rows(array_slice($starts, 0, 10));

    return ['career' => $career, 'by_team' => $byTeam, 'by_season' => $bySeason, 'best_games' => $best];
}

$fetchError = ($db === null);
$data = [];
$recentSeason = null;

// Cache the ~20 immutable historical leaderboard queries for 1 hour so the
// Records Hub doesn't re-scan 22 seasons of UNION ALL tables on every view.
$rotcHistCacheDir  = sys_get_temp_dir() . '/rotc-mfl-cache';
$rotcHistCacheFile = $rotcHistCacheDir . '/derived-history-hub-v2.ser';
$rotcHistCached    = null;
if (!$fetchError && empty($_GET['refresh']) && is_file($rotcHistCacheFile) && (time() - filemtime($rotcHistCacheFile)) < 3600) {
    $raw = @file_get_contents($rotcHistCacheFile);
    if ($raw !== false && $raw !== '') {
        $un = @unserialize($raw, ['allowed_classes' => false]);
        if (is_array($un) && isset($un['data'])) $rotcHistCached = $un;
    }
}

if (!$fetchError && $rotcHistCached !== null) {
    $recentSeason = $rotcHistCached['recentSeason'];
    $data         = $rotcHistCached['data'];
} elseif (!$fetchError) {
    // Only count a season as "current" once at least one game in it has a
    // real (non-zero) score on either side. MFL creates next season's league
    // shell (with a copied schedule) well before it's played, and an
    // unplayed 0.00-0.00 placeholder matchup can still carry a "T" result
    // from MFL despite nothing having been played, so checking for a result
    // alone isn't enough — no real fantasy matchup ever finishes 0-0.
    $recentSeason = (int) $db->query("
        SELECT MAX(season) FROM rotchist_mfl_games
        WHERE franchise1_score > 0 OR franchise2_score > 0
    ")->fetchColumn();
    if ($recentSeason <= 0) $recentSeason = null;

    // ------------------------------------------------------------------
    // SINGLE GAME
    // ------------------------------------------------------------------
    // Every team-game as its own row (team level), franchise name resolved
    // through the stable rotchist_franchises identity, falling back to the
    // season-specific MFL name if that link wasn't confidently resolved.
    $singleGameBase = "
        SELECT g.season, g.week, g.is_playoff, side.score, side.result,
               COALESCE(rf.current_name, mf.franchise_name, 'Unknown') AS team_name
        FROM rotchist_mfl_games g
        JOIN (
            SELECT id, season, week, is_playoff, franchise1_mfl_id AS mfl_id, franchise1_id AS fid, franchise1_score AS score, franchise1_result AS result FROM rotchist_mfl_games
            UNION ALL
            SELECT id, season, week, is_playoff, franchise2_mfl_id, franchise2_id, franchise2_score, franchise2_result FROM rotchist_mfl_games
        ) side ON side.id = g.id AND side.season = g.season AND side.week = g.week
        LEFT JOIN rotchist_franchises rf ON rf.id = side.fid
        LEFT JOIN rotchist_mfl_franchises mf ON mf.season = side.season AND mf.mfl_franchise_id = side.mfl_id
        WHERE side.score IS NOT NULL
    ";

    $data['most_points'] = $db->query($singleGameBase . " ORDER BY side.score DESC LIMIT 15")->fetchAll();
    $data['fewest_points'] = $db->query($singleGameBase . " ORDER BY side.score ASC LIMIT 15")->fetchAll();
    $data['most_in_loss'] = $db->query($singleGameBase . " AND side.result = 'L' ORDER BY side.score DESC LIMIT 15")->fetchAll();
    $data['fewest_in_win'] = $db->query($singleGameBase . " AND side.result = 'W' ORDER BY side.score ASC LIMIT 15")->fetchAll();

    $data['most_combined'] = $db->query("
        SELECT g.season, g.week,
               (g.franchise1_score + g.franchise2_score) AS combined,
               COALESCE(rf1.current_name, mf1.franchise_name, 'Unknown') AS team1,
               COALESCE(rf2.current_name, mf2.franchise_name, 'Unknown') AS team2
        FROM rotchist_mfl_games g
        LEFT JOIN rotchist_franchises rf1 ON rf1.id = g.franchise1_id
        LEFT JOIN rotchist_mfl_franchises mf1 ON mf1.season = g.season AND mf1.mfl_franchise_id = g.franchise1_mfl_id
        LEFT JOIN rotchist_franchises rf2 ON rf2.id = g.franchise2_id
        LEFT JOIN rotchist_mfl_franchises mf2 ON mf2.season = g.season AND mf2.mfl_franchise_id = g.franchise2_mfl_id
        WHERE g.franchise1_score IS NOT NULL AND g.franchise2_score IS NOT NULL
        ORDER BY combined DESC LIMIT 15
    ")->fetchAll();

    $data['closest_games'] = $db->query("
        SELECT g.season, g.week,
               ABS(g.franchise1_score - g.franchise2_score) AS margin,
               COALESCE(rf1.current_name, mf1.franchise_name, 'Unknown') AS team1,
               g.franchise1_score AS score1,
               COALESCE(rf2.current_name, mf2.franchise_name, 'Unknown') AS team2,
               g.franchise2_score AS score2
        FROM rotchist_mfl_games g
        LEFT JOIN rotchist_franchises rf1 ON rf1.id = g.franchise1_id
        LEFT JOIN rotchist_mfl_franchises mf1 ON mf1.season = g.season AND mf1.mfl_franchise_id = g.franchise1_mfl_id
        LEFT JOIN rotchist_franchises rf2 ON rf2.id = g.franchise2_id
        LEFT JOIN rotchist_mfl_franchises mf2 ON mf2.season = g.season AND mf2.mfl_franchise_id = g.franchise2_mfl_id
        WHERE g.franchise1_score IS NOT NULL AND g.franchise2_score IS NOT NULL AND g.franchise1_result <> 'T'
        ORDER BY margin ASC LIMIT 15
    ")->fetchAll();

    $data['biggest_blowouts'] = $db->query("
        SELECT g.season, g.week,
               ABS(g.franchise1_score - g.franchise2_score) AS margin,
               COALESCE(rf1.current_name, mf1.franchise_name, 'Unknown') AS team1,
               g.franchise1_score AS score1,
               COALESCE(rf2.current_name, mf2.franchise_name, 'Unknown') AS team2,
               g.franchise2_score AS score2
        FROM rotchist_mfl_games g
        LEFT JOIN rotchist_franchises rf1 ON rf1.id = g.franchise1_id
        LEFT JOIN rotchist_mfl_franchises mf1 ON mf1.season = g.season AND mf1.mfl_franchise_id = g.franchise1_mfl_id
        LEFT JOIN rotchist_franchises rf2 ON rf2.id = g.franchise2_id
        LEFT JOIN rotchist_mfl_franchises mf2 ON mf2.season = g.season AND mf2.mfl_franchise_id = g.franchise2_mfl_id
        WHERE g.franchise1_score IS NOT NULL AND g.franchise2_score IS NOT NULL
        ORDER BY margin DESC LIMIT 15
    ")->fetchAll();

    // ------------------------------------------------------------------
    // CAREER (regular season + playoffs combined, wins/losses/points)
    // ------------------------------------------------------------------
    $data['career_wins'] = $db->query("
        SELECT COALESCE(rf.current_name, 'Unknown') AS team_name,
               SUM(CASE WHEN side.result = 'W' THEN 1 ELSE 0 END) AS wins,
               SUM(CASE WHEN side.result = 'L' THEN 1 ELSE 0 END) AS losses,
               ROUND(SUM(side.score), 2) AS points
        FROM (
            SELECT franchise1_id AS fid, franchise1_result AS result, franchise1_score AS score FROM rotchist_mfl_games WHERE franchise1_score IS NOT NULL
            UNION ALL
            SELECT franchise2_id, franchise2_result, franchise2_score FROM rotchist_mfl_games WHERE franchise2_score IS NOT NULL
        ) side
        JOIN rotchist_franchises rf ON rf.id = side.fid
        GROUP BY side.fid
        ORDER BY wins DESC LIMIT 10
    ")->fetchAll();

    $data['career_points'] = $db->query("
        SELECT COALESCE(rf.current_name, 'Unknown') AS team_name,
               ROUND(SUM(side.score), 2) AS points
        FROM (
            SELECT franchise1_id AS fid, franchise1_score AS score FROM rotchist_mfl_games WHERE franchise1_score IS NOT NULL
            UNION ALL
            SELECT franchise2_id, franchise2_score FROM rotchist_mfl_games WHERE franchise2_score IS NOT NULL
        ) side
        JOIN rotchist_franchises rf ON rf.id = side.fid
        GROUP BY side.fid
        ORDER BY points DESC LIMIT 10
    ")->fetchAll();

    // ------------------------------------------------------------------
    // SEASON (single-season totals)
    // ------------------------------------------------------------------
    $data['season_wins'] = $db->query("
        SELECT side.season, COALESCE(rf.current_name, 'Unknown') AS team_name,
               SUM(CASE WHEN side.result = 'W' THEN 1 ELSE 0 END) AS wins,
               ROUND(SUM(side.score), 2) AS points
        FROM (
            SELECT season, franchise1_id AS fid, franchise1_result AS result, franchise1_score AS score FROM rotchist_mfl_games WHERE is_playoff = 0 AND franchise1_score IS NOT NULL
            UNION ALL
            SELECT season, franchise2_id, franchise2_result, franchise2_score FROM rotchist_mfl_games WHERE is_playoff = 0 AND franchise2_score IS NOT NULL
        ) side
        JOIN rotchist_franchises rf ON rf.id = side.fid
        GROUP BY side.season, side.fid
        ORDER BY wins DESC, points DESC LIMIT 10
    ")->fetchAll();

    $data['season_points'] = $db->query("
        SELECT side.season, COALESCE(rf.current_name, 'Unknown') AS team_name,
               ROUND(SUM(side.score), 2) AS points
        FROM (
            SELECT season, franchise1_id AS fid, franchise1_score AS score FROM rotchist_mfl_games WHERE franchise1_score IS NOT NULL
            UNION ALL
            SELECT season, franchise2_id, franchise2_score FROM rotchist_mfl_games WHERE franchise2_score IS NOT NULL
        ) side
        JOIN rotchist_franchises rf ON rf.id = side.fid
        GROUP BY side.season, side.fid
        ORDER BY points DESC LIMIT 10
    ")->fetchAll();

    // ------------------------------------------------------------------
    // POSTSEASON
    // ------------------------------------------------------------------
    $data['playoff_wins'] = $db->query("
        SELECT COALESCE(rf.current_name, 'Unknown') AS team_name,
               SUM(CASE WHEN side.result = 'W' THEN 1 ELSE 0 END) AS wins,
               SUM(CASE WHEN side.result = 'L' THEN 1 ELSE 0 END) AS losses
        FROM (
            SELECT franchise1_id AS fid, franchise1_result AS result FROM rotchist_mfl_games WHERE is_playoff = 1
            UNION ALL
            SELECT franchise2_id, franchise2_result FROM rotchist_mfl_games WHERE is_playoff = 1
        ) side
        JOIN rotchist_franchises rf ON rf.id = side.fid
        GROUP BY side.fid
        ORDER BY wins DESC LIMIT 10
    ")->fetchAll();

    $data['playoff_top_games'] = $db->query($singleGameBase . " AND g.is_playoff = 1 ORDER BY side.score DESC LIMIT 15")->fetchAll();

    // ------------------------------------------------------------------
    // MILESTONES (simple threshold-based ones)
    // ------------------------------------------------------------------
    $data['double_century'] = $db->query($singleGameBase . " AND side.score >= 200 ORDER BY side.score DESC")->fetchAll();

    // ------------------------------------------------------------------
    // PLAYER RECORDS
    // ------------------------------------------------------------------
    $plAll = rotc_player_all_boards($db);
    $data['player_positions'] = $plAll['positions'];
    $data['player_boards']    = $plAll['boards'];
}

// ------------------------------------------------------------------
// HEAD TO HEAD -- lifetime records, closest games/blowouts, and
// rivalries between any two franchises, sourced from the same
// rotchist_mfl_games atomic log as everything else on this page.
// Guarded by $fetchError like the rest of the page's data -- this used
// to call $db->query() unconditionally, which fatally crashed the whole
// page (not just showed the "not available" card) whenever $db was
// null, e.g. before config.php actually defined the ROTCHIST_READ_DB_*
// constants this file needs (see the require_once above, added
// 2026-07-18 -- this file never loaded config.php at all before that).
// ------------------------------------------------------------------
require_once __DIR__ . '/../includes/helmets.php';

$h2hFranchiseList = [];
$h2hNamesById = [];
$h2hMflIdByFranchise = [];
$h2hMostPlayed = [];
$h2hClosestRivalries = [];
$h2hTeamA = isset($_GET['teamA']) && ctype_digit((string) $_GET['teamA']) ? (int) $_GET['teamA'] : null;
$h2hTeamB = isset($_GET['teamB']) && ctype_digit((string) $_GET['teamB']) ? (int) $_GET['teamB'] : null;
$h2hSelected = null;

function rotc_h2h_helmet(?int $franchiseId, array $mflIdMap): ?string {
    if (!$franchiseId) return null;
    $mflId = $mflIdMap[$franchiseId] ?? null;
    return $mflId ? rotc_helmet_src($mflId) : null;
}

if (!$fetchError) {
    if ($rotcHistCached !== null && isset($rotcHistCached['h2hFranchiseList'])) {
        $h2hFranchiseList    = $rotcHistCached['h2hFranchiseList'];
        $h2hNamesById        = $rotcHistCached['h2hNamesById'];
        $h2hMflIdByFranchise = $rotcHistCached['h2hMflIdByFranchise'];
        $h2hMostPlayed       = $rotcHistCached['h2hMostPlayed'];
        $h2hClosestRivalries = $rotcHistCached['h2hClosestRivalries'];
    } else {
        $h2hFranchiseList = $db->query("SELECT id, current_name FROM rotchist_franchises ORDER BY current_name")->fetchAll();
        foreach ($h2hFranchiseList as $f) { $h2hNamesById[(int) $f['id']] = $f['current_name']; }

        // Helmet art keys off the CURRENT season's MFL franchise id (see
        // includes/helmets.php), so resolve stable rotchist_franchises.id ->
        // this-season mfl_franchise_id once, using the most recent real season
        // already computed above ($recentSeason), falling back to the latest
        // season on record if that's somehow unset.
        $h2hHelmetSeason = $recentSeason ?? (int) $db->query("SELECT MAX(season) FROM rotchist_mfl_franchises")->fetchColumn();
        if ($h2hHelmetSeason) {
            $stmt = $db->prepare("SELECT franchise_id, mfl_franchise_id FROM rotchist_mfl_franchises WHERE season = :season AND franchise_id IS NOT NULL");
            $stmt->execute(['season' => $h2hHelmetSeason]);
            foreach ($stmt->fetchAll() as $row) {
                $h2hMflIdByFranchise[(int) $row['franchise_id']] = $row['mfl_franchise_id'];
            }
        }

        // Rivalries -- every unique pair that has ever played, canonicalized via
        // LEAST/GREATEST so a franchise pair only shows up once regardless of
        // which side was "franchise1" in a given game.
        $h2hRivalries = $db->query("
            SELECT LEAST(franchise1_id, franchise2_id) AS fa, GREATEST(franchise1_id, franchise2_id) AS fb,
                   COUNT(*) AS games,
                   AVG(ABS(franchise1_score - franchise2_score)) AS avg_margin,
                   MAX(season) AS last_season
            FROM rotchist_mfl_games
            WHERE franchise1_id IS NOT NULL AND franchise2_id IS NOT NULL
              AND franchise1_score IS NOT NULL AND franchise2_score IS NOT NULL
            GROUP BY fa, fb
        ")->fetchAll();

        usort($h2hRivalries, fn($a, $b) => (int) $b['games'] <=> (int) $a['games']);
        $h2hMostPlayed = array_slice($h2hRivalries, 0, 8);

        $h2hEligibleForClosest = array_values(array_filter($h2hRivalries, fn($r) => (int) $r['games'] >= 5));
        usort($h2hEligibleForClosest, fn($a, $b) => (float) $a['avg_margin'] <=> (float) $b['avg_margin']);
        $h2hClosestRivalries = array_slice($h2hEligibleForClosest, 0, 8);

        if (!is_dir($rotcHistCacheDir)) @mkdir($rotcHistCacheDir, 0700, true);
        @file_put_contents($rotcHistCacheFile, serialize([
            'recentSeason'        => $recentSeason,
            'data'                => $data,
            'h2hFranchiseList'    => $h2hFranchiseList,
            'h2hNamesById'        => $h2hNamesById,
            'h2hMflIdByFranchise' => $h2hMflIdByFranchise,
            'h2hMostPlayed'       => $h2hMostPlayed,
            'h2hClosestRivalries' => $h2hClosestRivalries,
        ]), LOCK_EX);
    }

    // A specific pairing, selected via ?teamA=..&teamB=.. on this same page.
    if ($h2hTeamA && $h2hTeamB && $h2hTeamA !== $h2hTeamB && isset($h2hNamesById[$h2hTeamA]) && isset($h2hNamesById[$h2hTeamB])) {
        $stmt = $db->prepare("
            SELECT season, week, is_playoff, franchise1_id, franchise1_score, franchise2_id, franchise2_score
            FROM rotchist_mfl_games
            WHERE ((franchise1_id = :a AND franchise2_id = :b) OR (franchise1_id = :b AND franchise2_id = :a))
              AND franchise1_score IS NOT NULL AND franchise2_score IS NOT NULL
            ORDER BY season, week
        ");
        $stmt->execute(['a' => $h2hTeamA, 'b' => $h2hTeamB]);
        $h2hRows = $stmt->fetchAll();

        if ($h2hRows) {
            $aWins = 0; $bWins = 0; $ties = 0; $aPoints = 0.0; $bPoints = 0.0;
            $meetings = [];
            foreach ($h2hRows as $g) {
                $aIsF1 = (int) $g['franchise1_id'] === $h2hTeamA;
                $aScore = (float) ($aIsF1 ? $g['franchise1_score'] : $g['franchise2_score']);
                $bScore = (float) ($aIsF1 ? $g['franchise2_score'] : $g['franchise1_score']);
                $margin = round(abs($aScore - $bScore), 2);
                if ($aScore > $bScore) $aWins++;
                elseif ($bScore > $aScore) $bWins++;
                else $ties++;
                $aPoints += $aScore;
                $bPoints += $bScore;
                $meetings[] = [
                    'season' => (int) $g['season'], 'week' => (int) $g['week'], 'is_playoff' => (int) $g['is_playoff'],
                    'a_score' => $aScore, 'b_score' => $bScore, 'margin' => $margin,
                ];
            }

            $closest = $meetings;
            usort($closest, fn($x, $y) => $x['margin'] <=> $y['margin']);
            $blowouts = $meetings;
            usort($blowouts, fn($x, $y) => $y['margin'] <=> $x['margin']);

            // Current streak (from most recent meeting backward).
            $streakTeam = null; $streakLen = 0;
            for ($i = count($meetings) - 1; $i >= 0; $i--) {
                $m = $meetings[$i];
                $winner = $m['a_score'] > $m['b_score'] ? 'a' : ($m['b_score'] > $m['a_score'] ? 'b' : null);
                if ($i === count($meetings) - 1) { $streakTeam = $winner; $streakLen = $winner ? 1 : 0; continue; }
                if ($winner !== null && $winner === $streakTeam) { $streakLen++; } else { break; }
            }

            $h2hSelected = [
                'a_id' => $h2hTeamA, 'b_id' => $h2hTeamB,
                'a_name' => $h2hNamesById[$h2hTeamA], 'b_name' => $h2hNamesById[$h2hTeamB],
                'a_wins' => $aWins, 'b_wins' => $bWins, 'ties' => $ties,
                'a_points' => round($aPoints, 2), 'b_points' => round($bPoints, 2),
                'games' => count($meetings),
                'meetings' => array_reverse($meetings),
                'closest' => array_slice($closest, 0, 10),
                'blowouts' => array_slice($blowouts, 0, 10),
                'streak_team' => $streakTeam, 'streak_len' => $streakLen,
            ];
        }
    }
}

// This week's matchups, each with its all-time series (top of the Head to Head
// tab). The schedule comes live from MFL and the week rolls forward on its own
// once the previous one completes (rotc_current_recap_week(), the homepage
// recap's rule); the series counts every game in rotchist_mfl_games, which
// tools/rotchist_mfl_ingest.php refreshes weekly. Hidden when MFL has no
// scheduled matchups for the week (playoffs run off the bracket; offseason).
$h2hThisWeek = [];
$h2hThisWeekNum = null;
if (!$fetchError && defined('MFL_YEAR') && $h2hMflIdByFranchise) {
    try {
        require_once __DIR__ . '/../includes/mfl-api.php';
        require_once __DIR__ . '/../includes/weekly-recap.php';
        $twYear = (int) MFL_YEAR;
        $twDone = rotc_current_recap_week($twYear);
        $h2hThisWeekNum = $twDone ? (int) $twDone['week'] + 1 : 1;
        $twSched = mfl_cached_get('schedule', 3600, ['W' => $h2hThisWeekNum]);
        $twMatchups = mfl_normalize_list($twSched['schedule']['weeklySchedule']['matchup'] ?? null);

        $twStableId = array_flip(array_map('strval', $h2hMflIdByFranchise)); // MFL id -> stable id
        $twRecord = [];
        $st = $db->prepare("SELECT franchise_mfl_id, wins, losses, ties FROM rotchist_mfl_standings WHERE season = :s");
        $st->execute(['s' => $twYear]);
        foreach ($st->fetchAll() as $r) {
            $twRecord[$r['franchise_mfl_id']] = (int) $r['wins'] . '-' . (int) $r['losses'] . ((int) $r['ties'] ? '-' . (int) $r['ties'] : '');
        }
        $twSeries = $db->prepare("
            SELECT season, week, is_playoff, franchise1_id, franchise1_score, franchise2_score
            FROM rotchist_mfl_games
            WHERE ((franchise1_id = :a1 AND franchise2_id = :b1) OR (franchise1_id = :b2 AND franchise2_id = :a2))
              AND franchise1_score IS NOT NULL AND franchise2_score IS NOT NULL
            ORDER BY season DESC, week DESC
        ");

        foreach ($twMatchups as $mu) {
            $sides = mfl_normalize_list($mu['franchise'] ?? null);
            if (count($sides) !== 2) continue;
            // Away team first, home second, the way the schedule reads.
            if ((string) ($sides[0]['isHome'] ?? '0') === '1') $sides = [$sides[1], $sides[0]];
            $aMfl = (string) ($sides[0]['id'] ?? '');
            $bMfl = (string) ($sides[1]['id'] ?? '');
            $aId = $twStableId[$aMfl] ?? null;
            $bId = $twStableId[$bMfl] ?? null;
            if (!$aId || !$bId) continue;

            $twSeries->execute(['a1' => $aId, 'b1' => $bId, 'a2' => $aId, 'b2' => $bId]);
            $aW = 0; $bW = 0; $t = 0; $last = null;
            foreach ($twSeries->fetchAll() as $g) {
                $aIsF1 = (int) $g['franchise1_id'] === (int) $aId;
                $as = (float) ($aIsF1 ? $g['franchise1_score'] : $g['franchise2_score']);
                $bs = (float) ($aIsF1 ? $g['franchise2_score'] : $g['franchise1_score']);
                if ($as > $bs) $aW++; elseif ($bs > $as) $bW++; else $t++;
                if ($last === null) $last = ['season' => (int) $g['season'], 'week' => (int) $g['week'], 'playoff' => (int) $g['is_playoff'], 'a' => $as, 'b' => $bs];
            }
            $h2hThisWeek[] = [
                'a_id' => (int) $aId, 'b_id' => (int) $bId,
                'a_name' => $h2hNamesById[$aId] ?? ('Franchise #' . $aId),
                'b_name' => $h2hNamesById[$bId] ?? ('Franchise #' . $bId),
                'a_rec' => $twRecord[$aMfl] ?? null, 'b_rec' => $twRecord[$bMfl] ?? null,
                'a_wins' => $aW, 'b_wins' => $bW, 'ties' => $t, 'last' => $last,
            ];
        }
    } catch (Throwable $e) {
        $h2hThisWeek = []; // never let a schedule hiccup take down the records page
    }
}

/**
 * Football-field-styled win/loss share bar: green turf, yard lines, end
 * zones tinted with each team's helmet, a "line of scrimmage" marking the
 * lifetime win-share split between two franchises.
 */
function rotc_h2h_field_bar(string $aName, ?string $aHelmet, int $aWins, string $bName, ?string $bHelmet, int $bWins, int $ties): void {
    $total = max($aWins + $bWins + $ties, 1);
    $aPct = $aWins / $total;
    $splitX = 60 + $aPct * 880; // field runs x=60..940 between the end zones
    ob_start();
    ?>
    <div class="rotc-h2h-field-wrap">
      <svg viewBox="0 0 1000 170" class="rotc-h2h-field" preserveAspectRatio="none" role="img" aria-label="<?= htmlspecialchars($aName) ?> vs <?= htmlspecialchars($bName) ?> lifetime win share">
        <defs>
          <linearGradient id="rotcTurf" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#2d6a35"/>
            <stop offset="100%" stop-color="#1f4d27"/>
          </linearGradient>
        </defs>
        <rect x="0" y="0" width="1000" height="170" fill="url(#rotcTurf)"/>
        <?php for ($i = 0; $i <= 10; $i++): $x = 60 + $i * 88; ?>
          <line x1="<?= $x ?>" y1="20" x2="<?= $x ?>" y2="150" stroke="#ffffff" stroke-opacity="0.35" stroke-width="2"/>
        <?php endfor; ?>
        <rect x="0" y="0" width="60" height="170" fill="#00000055"/>
        <rect x="940" y="0" width="60" height="170" fill="#00000055"/>
        <rect x="<?= min($splitX, 934) ?>" y="0" width="6" height="170" fill="#FDFBF7"/>
        <?php if ($aHelmet): ?>
          <image href="<?= htmlspecialchars($aHelmet) ?>" x="6" y="49" width="48" height="72" preserveAspectRatio="xMidYMid meet"/>
        <?php endif; ?>
        <?php if ($bHelmet): ?>
          <image href="<?= htmlspecialchars($bHelmet) ?>" x="946" y="49" width="48" height="72" preserveAspectRatio="xMidYMid meet"/>
        <?php endif; ?>
        <text x="70" y="35" fill="#FDFBF7" font-size="22" font-weight="700" font-family="'Roboto Condensed',sans-serif"><?= $aWins ?></text>
        <text x="930" y="35" fill="#FDFBF7" font-size="22" font-weight="700" font-family="'Roboto Condensed',sans-serif" text-anchor="end"><?= $bWins ?></text>
        <?php if ($ties > 0): ?>
          <text x="500" y="35" fill="#FDFBF7" font-size="13" font-family="'Roboto Condensed',sans-serif" text-anchor="middle"><?= $ties ?> tie<?= $ties === 1 ? '' : 's' ?></text>
        <?php endif; ?>
      </svg>
      <div class="rotc-h2h-field-labels">
        <div class="rotc-h2h-field-label"><strong><?= htmlspecialchars($aName) ?></strong><span><?= round($aPct * 100) ?>% of series</span></div>
        <div class="rotc-h2h-field-label rotc-h2h-field-label-right"><strong><?= htmlspecialchars($bName) ?></strong><span><?= round((1 - $aPct) * 100) ?>% of series</span></div>
      </div>
    </div>
    <?php
    echo ob_get_clean();
}

/** Minimalist bar chart of margin-of-victory per meeting, colored by winner, turf-toned. */
function rotc_h2h_series_chart(array $meetings, string $aName, string $bName): void {
    if (!$meetings) return;
    $maxMargin = max(1.0, max(array_column($meetings, 'margin')));
    $n = count($meetings);
    $barGap = 6;
    $chartWidth = max(600, $n * 40);
    $barWidth = ($chartWidth - ($n - 1) * $barGap) / $n;
    ob_start();
    ?>
    <div class="rotc-h2h-series-wrap">
      <svg viewBox="0 0 <?= $chartWidth ?> 160" class="rotc-h2h-series" preserveAspectRatio="xMinYMid meet">
        <line x1="0" y1="130" x2="<?= $chartWidth ?>" y2="130" stroke="var(--line)" stroke-width="1"/>
        <?php foreach ($meetings as $i => $m):
          $x = $i * ($barWidth + $barGap);
          $h = 8 + ($m['margin'] / $maxMargin) * 100;
          $y = 130 - $h;
          $winnerA = $m['a_score'] > $m['b_score'];
          $tie = $m['a_score'] === $m['b_score'];
          $color = $tie ? 'var(--muted)' : ($winnerA ? 'var(--accent)' : 'var(--ink-2)');
          $label = 'S' . $m['season'] . ' W' . $m['week'] . ($m['is_playoff'] ? ' (playoff)' : '') . ': ' . htmlspecialchars($aName) . ' ' . $m['a_score'] . ' - ' . htmlspecialchars($bName) . ' ' . $m['b_score'];
        ?>
          <rect x="<?= $x ?>" y="<?= $y ?>" width="<?= $barWidth ?>" height="<?= $h ?>" rx="2" fill="<?= $color ?>">
            <title><?= $label ?></title>
          </rect>
          <text x="<?= $x + $barWidth / 2 ?>" y="146" font-size="9" fill="var(--muted)" text-anchor="middle" transform="rotate(90 <?= $x + $barWidth / 2 ?> 146)"><?= $m['season'] ?></text>
        <?php endforeach; ?>
      </svg>
      <p class="rotc-login-blurb">Bar height = margin of victory. <span style="color:var(--accent);font-weight:700;">&#9632;</span> <?= htmlspecialchars($aName) ?> win &nbsp; <span style="color:var(--ink-2);font-weight:700;">&#9632;</span> <?= htmlspecialchars($bName) ?> win</p>
    </div>
    <?php
    echo ob_get_clean();
}

/** Rivalry leaderboard row list -- helmets + names + games + avg margin, linking into the selector above. */
function rotc_h2h_rivalry_table(array $rows, array $namesById, array $mflIdMap, string $metricLabel, string $metricKey, string $suffix = ''): void {
    if (!$rows) {
        echo '<p>Not enough games played yet.</p>';
        return;
    }
    echo '<div class="rotc-h2h-rivalry-list">';
    foreach ($rows as $r) {
        $aId = (int) $r['fa']; $bId = (int) $r['fb'];
        $aName = $namesById[$aId] ?? ('Franchise #' . $aId);
        $bName = $namesById[$bId] ?? ('Franchise #' . $bId);
        $aHelmet = rotc_h2h_helmet($aId, $mflIdMap);
        $bHelmet = rotc_h2h_helmet($bId, $mflIdMap);
        $metric = $metricKey === 'avg_margin' ? number_format((float) $r[$metricKey], 1) : (int) $r[$metricKey];
        echo '<a class="rotc-h2h-rivalry-row" href="?teamA=' . $aId . '&teamB=' . $bId . '#hist-h2h">';
        echo '<span class="rotc-h2h-rivalry-team">';
        if ($aHelmet) echo '<img src="' . htmlspecialchars($aHelmet) . '" alt="" class="rotc-h2h-mini-helmet">';
        echo htmlspecialchars($aName) . '</span>';
        echo '<span class="rotc-h2h-rivalry-vs">vs</span>';
        echo '<span class="rotc-h2h-rivalry-team">';
        if ($bHelmet) echo '<img src="' . htmlspecialchars($bHelmet) . '" alt="" class="rotc-h2h-mini-helmet">';
        echo htmlspecialchars($bName) . '</span>';
        echo '<span class="rotc-h2h-rivalry-metric">' . htmlspecialchars((string) $metric) . htmlspecialchars($suffix) . ' ' . htmlspecialchars($metricLabel) . '</span>';
        echo '</a>';
    }
    echo '</div>';
}

// ------------------------------------------------------------------
// PLAYER LOOKUP -- ?pq=<name search> or ?player=<MFL id>. Not cached:
// one player's rows are an indexed lookup (idx_player).
// ------------------------------------------------------------------
$plQuery   = isset($_GET['pq']) ? trim((string) $_GET['pq']) : '';
$plId      = isset($_GET['player']) && preg_match('/^\d{1,10}$/', (string) $_GET['player']) ? (string) $_GET['player'] : null;
$plMatches = [];
$plPlayer  = null;
$plError   = false;
$plFuzzy   = false;
if (!$fetchError) {
    try {
        if ($plId === null && $plQuery !== '' && mb_strlen($plQuery) <= 60) {
            // Every word must appear somewhere in the name, so "josh allen"
            // matches MFL's "Allen, Josh".
            $words = array_slice(array_filter(preg_split('/[\s,]+/', $plQuery)), 0, 4);
            // No exact hit? Retry where a word may also SOUND like the first
            // or last name (SOUNDEX), so "demarius thomas" finds Demaryius.
            foreach ([false, true] as $fuzzy) {
                if (!$words || $plMatches) break;
                $conds = []; $params = [];
                foreach (array_values($words) as $i => $w) {
                    $like = "p.name LIKE :w$i";
                    $params["w$i"] = '%' . addcslashes($w, '%_\\') . '%';
                    // Only for name-like words: a code ending "000" (e.g. "zzzz",
                    // "aaa") would sound like half the league.
                    if ($fuzzy && mb_strlen($w) >= 3 && substr(soundex($w), -3) !== '000') {
                        $like = "($like OR SOUNDEX(SUBSTRING_INDEX(p.name, ', ', -1)) = SOUNDEX(:s$i)"
                              . " OR SOUNDEX(SUBSTRING_INDEX(p.name, ', ', 1)) = SOUNDEX(:t$i))";
                        $params["s$i"] = $w; $params["t$i"] = $w;
                    }
                    $conds[] = $like;
                }
                $st = $db->prepare("
                    SELECT p.id AS player_id, p.name AS player_name, p.position, p.nfl_team,
                           COUNT(DISTINCT CASE WHEN pg.status = 'starter' THEN CONCAT(pg.season, '-', pg.week, '-', pg.franchise_mfl_id) END) AS starts,
                           MIN(pg.season) AS first_season, MAX(pg.season) AS last_season
                    FROM rotchist_mfl_players p JOIN rotchist_mfl_player_games pg ON pg.player_id = p.id
                    WHERE " . implode(' AND ', $conds) . "
                    GROUP BY p.id, p.name, p.position, p.nfl_team
                    ORDER BY starts DESC LIMIT 25");
                $st->execute($params);
                $plMatches = rotc_player_rows($st->fetchAll());
                $plFuzzy = $fuzzy && $plMatches;
            }
            if ($plMatches) {
                // One match, or exactly one whose full name is what was typed
                // ("josh allen" opens Josh Allen, not the list with Hines-Allen).
                $exact = array_values(array_filter($plMatches, fn($m) => strcasecmp($m['player_name'], preg_replace('/\s+/', ' ', $plQuery)) === 0));
                if (count($plMatches) === 1) $exact = $plMatches;
                if (count($exact) === 1) { $plId = (string) $exact[0]['player_id']; $plMatches = []; }
            }
        }
        if ($plId !== null) {
            $st = $db->prepare("SELECT id, name, position, nfl_team FROM rotchist_mfl_players WHERE id = :id");
            $st->execute(['id' => $plId]);
            $plPlayer = $st->fetch() ?: null;
        }
        if ($plPlayer) {
            // One indexed fetch of this player's weeks (doubleheaders
            // collapsed), oldest first; everything below is built from it.
            $t = ROTC_PG_TEAM;
            $st = $db->prepare("
                SELECT pg.season, pg.week, pg.is_playoff, pg.franchise_mfl_id, $t AS fantasy_team, pg.status, pg.score
                FROM " . rotc_pg_weeks_sql('player_id = :id') . " pg
                LEFT JOIN rotchist_franchises rf ON rf.id = pg.franchise_id
                LEFT JOIN rotchist_mfl_franchises mf ON mf.season = pg.season AND mf.mfl_franchise_id = pg.franchise_mfl_id
                ORDER BY pg.season, pg.week");
            $st->execute(['id' => $plId]);
            $weeks = $st->fetchAll();
            $plPlayer['titles'] = rotc_championship_rosters($db)['players'][$plId] ?? [];
            ksort($plPlayer['titles']);
            $plPlayer += rotc_player_profile($weeks, $plPlayer['titles']);
            // By Fantasy Team: a stint that won a title gets a gold row with
            // its trophies in front of the team name.
            foreach ($plPlayer['by_team'] as &$stint) {
                if (!$stint['titles']) continue;
                $stint['_row_class'] = 'rotc-row-champ';
                $lead = '';
                foreach ($stint['titles'] as $yr => $tt) {
                    $lead .= '<span class="rotc-title-tag" title="' . htmlspecialchars(rotc_title_tip($yr, $tt)) . '">' . rotc_trophy_svg(13, $tt['started']) . $yr . '</span>';
                }
                $stint['_lead_html'] = $lead;
            }
            unset($stint);

            // Photo + bio, same source as the hover cards (ESPN headshot via
            // the espn_id on MFL's DETAILS=1 record). One small PLAYERS=<id>
            // call for the player's last season (a retiree is only in that
            // year's player DB), cached a week, never the whole season's DB.
            $plPlayer['photo'] = null; $plPlayer['bio'] = [];
            if (defined('MFL_YEAR')) {
                try {
                    require_once __DIR__ . '/../includes/mfl-api.php';
                    require_once __DIR__ . '/../includes/player-hover.php';
                    $lastYr = $plPlayer['career'] ? min((int) MFL_YEAR, (int) $plPlayer['career']['last_season']) : (int) MFL_YEAR;
                    $raw = mfl_cached_get_year('players', $lastYr, 604800, ['PLAYERS' => $plId, 'DETAILS' => 1], false);
                    $pd = null;
                    foreach (mfl_normalize_list($raw['players']['player'] ?? null) as $p) {
                        if ((string) ($p['id'] ?? '') === $plId) { $pd = $p; break; }
                    }
                    $plPlayer['photo'] = rotc_espn_photo($pd);
                    $ht = (int) ($pd['height'] ?? 0);
                    if ($pd) $plPlayer['bio'] = array_values(array_filter([$pd['college'] ?? '', $ht ? intdiv($ht, 12) . "'" . ($ht % 12) . '"' : '', !empty($pd['weight']) ? $pd['weight'] . ' lbs' : '']));
                } catch (Throwable $e) {
                    error_log('history player photo: ' . $e->getMessage());
                }
            }
            // Active = in MFL's current player list (same set as the table
            // flair). Only when that set is unknown do we fall back to the old
            // rule: still on a ROTC roster in the latest season played.
            $activeSet = rotc_active_player_set();
            $plPlayer['active'] = $activeSet !== null
                ? isset($activeSet[$plId])
                : ($plPlayer['career'] && $recentSeason && (int) $plPlayer['career']['last_season'] >= $recentSeason);
        }
    } catch (Throwable $e) {
        error_log('history player lookup: ' . $e->getMessage());
        $plMatches = []; $plPlayer = null; $plError = true;
    }
}
$histActivePanel = ($h2hTeamA && $h2hTeamB) ? 'hist-h2h'
    : (($plQuery !== '' || $plId !== null) ? 'hist-players' : 'hist-single-game');
?>

<div class="home-grid">
  <main class="home-main" style="width:100%;">

    <?php if ($fetchError): ?>
      <div class="card">
        <p>League history data isn't available right now — the rotchist_ read-only database connection isn't configured yet. Add the ROTCHIST_READ_DB_* constants to config.php (see includes/rotchist-db.php).</p>
      </div>
    <?php else: ?>

    <?php $histHidden = fn(string $id): string => $histActivePanel === $id ? '' : ' hidden'; ?>
    <div class="rotc-history-layout">
      <nav class="rotc-history-nav" aria-label="Records categories">
        <button type="button" class="<?= $histActivePanel === 'hist-single-game' ? 'active' : '' ?>" data-target="hist-single-game">Single Game</button>
        <button type="button" class="<?= $histActivePanel === 'hist-single-season' ? 'active' : '' ?>" data-target="hist-single-season">Single Season</button>
        <button type="button" class="<?= $histActivePanel === 'hist-career' ? 'active' : '' ?>" data-target="hist-career">Career</button>
        <button type="button" class="<?= $histActivePanel === 'hist-postseason' ? 'active' : '' ?>" data-target="hist-postseason">Postseason</button>
        <button type="button" class="<?= $histActivePanel === 'hist-milestones' ? 'active' : '' ?>" data-target="hist-milestones">Milestones</button>
        <button type="button" class="<?= $histActivePanel === 'hist-h2h' ? 'active' : '' ?>" data-target="hist-h2h">Head to Head</button>
        <button type="button" class="<?= $histActivePanel === 'hist-players' ? 'active' : '' ?>" data-target="hist-players">Player Records</button>
        <button type="button" class="<?= $histActivePanel === 'hist-trade-market' ? 'active' : '' ?>" data-target="hist-trade-market">Trade Market</button>
      </nav>

      <div class="rotc-history-content">

        <div class="card rotc-history-panel" id="hist-single-game"<?= $histHidden('hist-single-game') ?>>
          <h3>Most Points Scored</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team_name' => 'Team', 'score' => 'Score'], $data['most_points'], 'No data yet.', $recentSeason); ?>
          <h3>Fewest Points Scored</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team_name' => 'Team', 'score' => 'Score'], $data['fewest_points'], 'No data yet.', $recentSeason); ?>
          <h3>Most Points Scored in a Loss</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team_name' => 'Team', 'score' => 'Score'], $data['most_in_loss'], 'No data yet.', $recentSeason); ?>
          <h3>Fewest Points Scored in a Win</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team_name' => 'Team', 'score' => 'Score'], $data['fewest_in_win'], 'No data yet.', $recentSeason); ?>
          <h3>Most Combined Points</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team1' => 'Team', 'team2' => 'Team', 'combined' => 'Combined'], $data['most_combined'], 'No data yet.', $recentSeason); ?>
          <h3>Biggest Blowouts</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team1' => 'Team', 'score1' => 'Score', 'team2' => 'Team', 'score2' => 'Score', 'margin' => 'Margin'], $data['biggest_blowouts'], 'No data yet.', $recentSeason); ?>
          <h3>Closest Games</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team1' => 'Team', 'score1' => 'Score', 'team2' => 'Team', 'score2' => 'Score', 'margin' => 'Margin'], $data['closest_games'], 'No data yet.', $recentSeason); ?>
        </div>

        <div class="card rotc-history-panel" id="hist-single-season"<?= $histHidden('hist-single-season') ?>>
          <h3>Most Wins in a Season</h3>
          <?php rotchist_table(['season' => 'Season', 'team_name' => 'Team', 'wins' => 'Wins', 'points' => 'Points'], $data['season_wins'], 'No data yet.', $recentSeason); ?>
          <h3>Most Points in a Season</h3>
          <?php rotchist_table(['season' => 'Season', 'team_name' => 'Team', 'points' => 'Points'], $data['season_points'], 'No data yet.', $recentSeason); ?>
        </div>

        <div class="card rotc-history-panel" id="hist-career"<?= $histHidden('hist-career') ?>>
          <p style="margin-top:0;color:var(--muted);font-size:13px;">Covers 2004&ndash;present — MFL has no record of this league's 2003 season.</p>
          <h3>Wins</h3>
          <?php rotchist_table(['team_name' => 'Team', 'wins' => 'Wins', 'losses' => 'Losses', 'points' => 'Points'], $data['career_wins'], 'No data yet.', $recentSeason); ?>
          <h3>Points Scored</h3>
          <?php rotchist_table(['team_name' => 'Team', 'points' => 'Points'], $data['career_points'], 'No data yet.', $recentSeason); ?>
        </div>

        <div class="card rotc-history-panel" id="hist-postseason"<?= $histHidden('hist-postseason') ?>>
          <h3>Playoff Wins</h3>
          <?php rotchist_table(['team_name' => 'Team', 'wins' => 'Wins', 'losses' => 'Losses'], $data['playoff_wins'], 'No data yet.', $recentSeason); ?>
          <h3>Top Playoff Game Scores</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team_name' => 'Team', 'score' => 'Score'], $data['playoff_top_games'], 'No data yet.', $recentSeason); ?>
        </div>

        <div class="card rotc-history-panel" id="hist-milestones"<?= $histHidden('hist-milestones') ?>>
          <h3>200+ Point Games</h3>
          <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'team_name' => 'Team', 'score' => 'Score'], $data['double_century'], 'No 200-point games yet.', $recentSeason); ?>
        </div>

        <div class="card rotc-history-panel" id="hist-players"<?= $histHidden('hist-players') ?>>
          <h3>Player Lookup</h3>
          <form method="get" action="#hist-players" class="rotc-h2h-selector">
            <input type="search" name="pq" value="<?= htmlspecialchars($plQuery) ?>" placeholder="Player name, e.g. Josh Allen" aria-label="Player name" class="rotc-player-search">
            <button type="submit" class="rotc-btn rotc-btn-small">Look up</button>
          </form>
          <?php if ($plError): ?>
            <p>Player lookup is temporarily unavailable. Please try again shortly.</p>
          <?php elseif ($plQuery !== '' && !$plPlayer && !$plMatches): ?>
            <p>No player matching &ldquo;<?= htmlspecialchars($plQuery) ?>&rdquo; has played for an ROTC team.</p>
          <?php elseif ($plMatches): ?>
            <p style="margin-bottom:6px;"><?= $plFuzzy ? 'No exact match for &ldquo;' . htmlspecialchars($plQuery) . '&rdquo; &mdash; did you mean:' : 'Several players match &mdash; pick one:' ?></p>
            <?php rotchist_table(['player_name' => 'Player', 'position' => 'Pos', 'nfl_team' => 'NFL', 'span' => 'Seasons', 'starts' => 'Starts'], $plMatches, '', null, ['player_name' => 'player_id']); ?>
          <?php elseif ($plId !== null && !$plPlayer): ?>
            <p>That player isn't in the league history.</p>
          <?php elseif ($plPlayer): $c = $plPlayer['career']; ?>
            <?php $plActive = !empty($plPlayer['active']); ?>
            <div class="rotc-player-card">
              <div class="rotc-pcard-hero">
                <div class="rotc-pcard-photo">
                  <?php if (!empty($plPlayer['photo'])): ?>
                    <img src="<?= htmlspecialchars($plPlayer['photo']) ?>" alt="" loading="lazy" onerror="this.remove()">
                  <?php endif; ?>
                  <span class="rotc-pcard-pos"><?= htmlspecialchars($plPlayer['position'] === 'PK' ? 'K' : (string) $plPlayer['position']) ?></span>
                </div>
                <div class="rotc-pcard-id">
                  <div class="rotc-pcard-kicker">ROTC Player Profile</div>
                  <h3 class="rotc-pcard-name"><?= htmlspecialchars(rotc_player_display((string) $plPlayer['name'])) ?><?php if (rotc_active_player_set() !== null): ?> <span class="rotc-status-pill <?= $plActive ? 'is-active' : 'is-retired' ?>"><?= $plActive ? 'Active' : 'Retired' ?></span><?php endif; ?></h3>
                  <div class="rotc-pcard-bio">
                    <?php if ($plActive && function_exists('rotc_team_logo_img')) echo rotc_team_logo_img($plPlayer['nfl_team'] ?: null, 18); ?>
                    <?= htmlspecialchars(implode(' · ', array_filter(array_merge([$plActive ? (string) $plPlayer['nfl_team'] : ''], $plPlayer['bio'] ?? [])))) ?>
                  </div>
                  <?php if (!empty($plPlayer['titles'])): ?>
                    <div class="rotc-pcard-titles" aria-label="Championship rosters">
                      <?php foreach ($plPlayer['titles'] as $yr => $tt): ?>
                        <span class="rotc-pcard-title<?= $tt['started'] ? '' : ' is-bench' ?>" title="<?= htmlspecialchars(rotc_title_tip($yr, $tt)) ?>"><?= rotc_trophy_svg(14, $tt['started']) ?><?= (int) $yr ?></span>
                      <?php endforeach; ?>
                    </div>
                  <?php endif; ?>
                  <?php if ($c): ?>
                    <div class="rotc-pcard-stats">
                      <div><b><?= htmlspecialchars($c['span']) ?></b><span>Seasons</span></div>
                      <div><b><?= (int) $c['teams'] ?></b><span>ROTC Teams</span></div>
                      <div><b><?= (int) $c['starts'] ?></b><span>Starts</span></div>
                      <div class="hi"><b><?= htmlspecialchars(number_format((float) $c['points'], 1)) ?></b><span>Points</span></div>
                      <div><b><?= $c['avg'] !== null ? htmlspecialchars(number_format((float) $c['avg'], 1)) : '–' ?></b><span>Per Start</span></div>
                      <div><b><?= $c['best'] !== null ? htmlspecialchars(number_format((float) $c['best'], 1)) : '–' ?></b><span>Best Game</span></div>
                      <div><b><?= (int) $c['weeks'] - (int) $c['starts'] ?></b><span>Bench Wks (<?= htmlspecialchars(number_format((float) $c['bench_points'], 1)) ?> pts)</span></div>
                    </div>
                  <?php endif; ?>
                </div>
              </div>
              <div class="rotc-pcard-body">
              <?php if (!$c): ?>
                <p style="margin:0;">No ROTC games on record.</p>
              <?php else: ?>
                <?php $plCols = ['weeks' => 'Rostered', 'starts' => 'Starts', 'points' => 'Points', 'avg' => 'Avg', 'best' => 'Best', 'bench_points' => 'Bench Pts']; ?>
                <h3>By Fantasy Team</h3>
                <?php rotchist_table(['fantasy_team' => 'Team', 'span' => 'Stint'] + $plCols, $plPlayer['by_team']); ?>
                <h3>By Season</h3>
                <?php rotchist_table(['season' => 'Season', 'fantasy_team' => 'Team'] + $plCols, $plPlayer['by_season'], 'No data yet.', $recentSeason); ?>
                <h3>Best Games</h3>
                <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'fantasy_team' => 'Team', 'score' => 'Score'], $plPlayer['best_games'], 'No starts yet.', $recentSeason); ?>
              <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>

          <?php $plBoards = $data['player_boards'] ?? []; $plPositions = $data['player_positions'] ?? []; ?>
          <div class="rotc-pos-filter" role="group" aria-label="Filter by position">
            <button type="button" class="active" data-pos="ALL">All</button>
            <?php foreach ($plPositions as $pos): ?>
              <button type="button" data-pos="<?= htmlspecialchars($pos) ?>"><?= htmlspecialchars($pos === 'PK' ? 'K' : ($pos === 'Def' ? 'DEF' : $pos)) ?></button>
            <?php endforeach; ?>
          </div>
          <p style="color:var(--muted);font-size:13px;margin-top:0;">Points are starter points only (what counted on the scoreboard), regular season and playoffs, 2004&ndash;present. Click a player to see their full ROTC history. (P) = playoff game.</p>
          <?php if (rotc_active_player_set() !== null): ?>
            <p class="rotc-player-legend">Gold-tinted rows are players still in the NFL. <span class="rotc-ret-pill">RET</span> marks a retired player.</p>
          <?php endif; ?>
          <?php
          $plLink = ['player_name' => 'player_id'];
          $plActiveSet = rotc_active_player_set();
          $plChampBoards = $db ? rotc_championship_board(rotc_championship_rosters($db), array_keys($plBoards)) : [];
          foreach ($plBoards as $pos => $b):
              $showPos = $pos === 'ALL';
          ?>
            <div class="rotc-pos-block" data-pos="<?= htmlspecialchars($pos) ?>"<?= $pos === 'ALL' ? '' : ' hidden' ?>>
              <?php $cb = $plChampBoards[$pos] ?? []; if ($cb): ?>
                <h3>Most Championship Rosters</h3>
                <p class="rotc-player-legend">On the champion's roster for the title game, started or not, 2004&ndash;present. <span class="rotc-tc-key"><?= rotc_trophy_svg(13, true) ?> started the final</span> <span class="rotc-tc-key"><?= rotc_trophy_svg(13, false) ?> on the bench</span></p>
                <ol class="rotc-trophy-case">
                  <?php foreach ($cb as $r): $isAct = $plActiveSet !== null && isset($plActiveSet[$r['player_id']]); ?>
                    <li class="<?= $isAct ? 'rotc-player-active' : '' ?>">
                      <span class="rotc-tc-rank"><?= (int) $r['rank'] ?></span>
                      <span class="rotc-tc-who">
                        <a href="?player=<?= rawurlencode($r['player_id']) ?>#hist-players"><?= htmlspecialchars($r['player_name']) ?></a>
                        <?php if ($showPos && $r['position'] !== ''): ?><span class="rotc-tc-pos"><?= htmlspecialchars($r['position'] === 'PK' ? 'K' : ($r['position'] === 'Def' ? 'DEF' : $r['position'])) ?></span><?php endif; ?>
                        <?php if ($plActiveSet !== null && !$isAct): ?><span class="rotc-ret-pill" title="Retired">RET</span><?php endif; ?>
                      </span>
                      <span class="rotc-tc-cups">
                        <?php foreach ($r['seasons'] as $yr => $tt): ?>
                          <span class="rotc-tc-cup<?= $tt['started'] ? '' : ' is-bench' ?>" title="<?= htmlspecialchars(rotc_title_tip($yr, $tt)) ?>"><?= rotc_trophy_svg(22, $tt['started']) ?><i>&rsquo;<?= htmlspecialchars(substr((string) $yr, 2)) ?></i></span>
                        <?php endforeach; ?>
                      </span>
                      <span class="rotc-tc-n"><?= (int) $r['titles'] ?></span>
                    </li>
                  <?php endforeach; ?>
                </ol>
              <?php endif; ?>
              <h3>Career Points</h3>
              <?php rotchist_table(['player_name' => 'Player'] + ($showPos ? ['position' => 'Pos'] : []) + ['span' => 'Seasons', 'teams' => 'ROTC Teams', 'starts' => 'Starts', 'points' => 'Points', 'avg' => 'Avg', 'best' => 'Best'], $b['career'], 'No data yet.', null, $plLink); ?>
              <h3>Best Career Average (min. 30 starts)</h3>
              <?php rotchist_table(['player_name' => 'Player'] + ($showPos ? ['position' => 'Pos'] : []) + ['span' => 'Seasons', 'starts' => 'Starts', 'points' => 'Points', 'avg' => 'Avg'], $b['career_avg'], 'No data yet.', null, $plLink); ?>
              <h3>Most Points for One Team</h3>
              <?php rotchist_table(['player_name' => 'Player'] + ($showPos ? ['position' => 'Pos'] : []) + ['fantasy_team' => 'Fantasy Team', 'span' => 'Seasons', 'starts' => 'Starts', 'points' => 'Points', 'avg' => 'Avg'], $b['with_team'], 'No data yet.', null, $plLink); ?>
              <h3>Best Single Season</h3>
              <?php rotchist_table(['season' => 'Season', 'player_name' => 'Player'] + ($showPos ? ['position' => 'Pos'] : []) + ['fantasy_team' => 'Fantasy Team', 'starts' => 'Starts', 'points' => 'Points', 'avg' => 'Avg'], $b['season'], 'No data yet.', $recentSeason, $plLink); ?>
              <h3>Top Individual Games &mdash; Starters</h3>
              <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'player_name' => 'Player'] + ($showPos ? ['position' => 'Pos'] : []) + ['fantasy_team' => 'Fantasy Team', 'score' => 'Score'], $b['game'], 'No data yet.', $recentSeason, $plLink); ?>
              <h3>Top Individual Games &mdash; Bench</h3>
              <?php rotchist_table(['season' => 'Season', 'week' => 'Week', 'player_name' => 'Player'] + ($showPos ? ['position' => 'Pos'] : []) + ['fantasy_team' => 'Fantasy Team', 'score' => 'Score'], $b['bench'], 'No data yet.', $recentSeason, $plLink); ?>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="card rotc-history-panel" id="hist-h2h"<?= $histHidden('hist-h2h') ?>>
          <?php if ($h2hThisWeek): ?>
            <h3>Week <?= (int) $h2hThisWeekNum ?> Matchups &mdash; All-Time Series</h3>
            <div class="rotc-h2h-rivalry-list">
              <?php foreach ($h2hThisWeek as $m):
                $aH = rotc_h2h_helmet($m['a_id'], $h2hMflIdByFranchise);
                $bH = rotc_h2h_helmet($m['b_id'], $h2hMflIdByFranchise);
                $games = $m['a_wins'] + $m['b_wins'] + $m['ties'];
                if ($games === 0) {
                    $series = 'First meeting';
                } else {
                    $tieTxt = $m['ties'] ? '-' . $m['ties'] : '';
                    if ($m['a_wins'] === $m['b_wins']) $series = 'Series tied ' . $m['a_wins'] . '-' . $m['b_wins'] . $tieTxt;
                    elseif ($m['a_wins'] > $m['b_wins']) $series = $m['a_name'] . ' leads ' . $m['a_wins'] . '-' . $m['b_wins'] . $tieTxt;
                    else $series = $m['b_name'] . ' leads ' . $m['b_wins'] . '-' . $m['a_wins'] . $tieTxt;
                    $l = $m['last'];
                    $series .= ' · last met ' . $l['season'] . ($l['playoff'] ? ' playoffs' : '') . ' wk ' . $l['week']
                        . ' (' . number_format($l['a'], 1) . '-' . number_format($l['b'], 1) . ')';
                }
              ?>
                <a class="rotc-h2h-rivalry-row" href="?teamA=<?= $m['a_id'] ?>&teamB=<?= $m['b_id'] ?>#hist-h2h">
                  <span class="rotc-h2h-rivalry-team"><?php if ($aH): ?><img src="<?= htmlspecialchars($aH) ?>" alt="" class="rotc-h2h-mini-helmet"><?php endif; ?><?= htmlspecialchars($m['a_name']) ?><?= $m['a_rec'] ? ' (' . htmlspecialchars($m['a_rec']) . ')' : '' ?></span>
                  <span class="rotc-h2h-rivalry-vs">at</span>
                  <span class="rotc-h2h-rivalry-team"><?php if ($bH): ?><img src="<?= htmlspecialchars($bH) ?>" alt="" class="rotc-h2h-mini-helmet"><?php endif; ?><?= htmlspecialchars($m['b_name']) ?><?= $m['b_rec'] ? ' (' . htmlspecialchars($m['b_rec']) . ')' : '' ?></span>
                  <span class="rotc-h2h-rivalry-metric"><?= htmlspecialchars($series) ?></span>
                </a>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <h3>Compare Two Franchises</h3>
          <form method="get" action="#hist-h2h" class="rotc-h2h-selector">
            <select name="teamA">
              <option value="">-- choose a team --</option>
              <?php foreach ($h2hFranchiseList as $f): ?>
                <option value="<?= (int) $f['id'] ?>"<?= $h2hTeamA === (int) $f['id'] ? ' selected' : '' ?>><?= htmlspecialchars($f['current_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <span class="rotc-h2h-selector-vs">vs</span>
            <select name="teamB">
              <option value="">-- choose a team --</option>
              <?php foreach ($h2hFranchiseList as $f): ?>
                <option value="<?= (int) $f['id'] ?>"<?= $h2hTeamB === (int) $f['id'] ? ' selected' : '' ?>><?= htmlspecialchars($f['current_name']) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="rotc-btn rotc-btn-small">Compare</button>
          </form>

          <?php if ($h2hTeamA && $h2hTeamB && $h2hTeamA === $h2hTeamB): ?>
            <p class="rotc-login-error">Pick two different teams.</p>
          <?php elseif ($h2hTeamA && $h2hTeamB && !$h2hSelected): ?>
            <p>These two franchises haven't played each other yet.</p>
          <?php elseif ($h2hSelected): ?>
            <?php
              $selAHelmet = rotc_h2h_helmet($h2hSelected['a_id'], $h2hMflIdByFranchise);
              $selBHelmet = rotc_h2h_helmet($h2hSelected['b_id'], $h2hMflIdByFranchise);
            ?>
            <h3>Lifetime Series</h3>
            <?php rotc_h2h_field_bar($h2hSelected['a_name'], $selAHelmet, $h2hSelected['a_wins'], $h2hSelected['b_name'], $selBHelmet, $h2hSelected['b_wins'], $h2hSelected['ties']); ?>
            <p class="rotc-h2h-summary">
              <?= (int) $h2hSelected['games'] ?> all-time meetings &middot;
              <?= htmlspecialchars($h2hSelected['a_name']) ?> <?= $h2hSelected['a_points'] ?> pts &ndash; <?= htmlspecialchars($h2hSelected['b_name']) ?> <?= $h2hSelected['b_points'] ?> pts
              <?php if ($h2hSelected['streak_team']): ?>
                &middot; <?= htmlspecialchars($h2hSelected['streak_team'] === 'a' ? $h2hSelected['a_name'] : $h2hSelected['b_name']) ?> has won <?= (int) $h2hSelected['streak_len'] ?> straight
              <?php endif; ?>
            </p>

            <h3>Margin by Season</h3>
            <?php rotc_h2h_series_chart($h2hSelected['meetings'], $h2hSelected['a_name'], $h2hSelected['b_name']); ?>

            <?php $h2hCols = ['season' => 'Season', 'week' => 'Week', 'a_score' => $h2hSelected['a_name'], 'b_score' => $h2hSelected['b_name'], 'margin' => 'Margin']; ?>
            <h3>Closest Games</h3>
            <?php rotchist_table($h2hCols, $h2hSelected['closest']); ?>

            <h3>Biggest Blowouts</h3>
            <?php rotchist_table($h2hCols, $h2hSelected['blowouts']); ?>

            <h3>All Meetings</h3>
            <?php rotchist_table($h2hCols, $h2hSelected['meetings']); ?>
          <?php endif; ?>

          <h3>Rivalries — Most Games Played</h3>
          <?php rotc_h2h_rivalry_table($h2hMostPlayed, $h2hNamesById, $h2hMflIdByFranchise, 'games played', 'games'); ?>

          <h3>Rivalries — Closest Series (min. 5 games)</h3>
          <?php rotc_h2h_rivalry_table($h2hClosestRivalries, $h2hNamesById, $h2hMflIdByFranchise, 'avg margin', 'avg_margin', ' pts'); ?>
        </div>

        <div class="card rotc-history-panel" id="hist-trade-market"<?= $histHidden('hist-trade-market') ?>>
          <?php
          // Trade offers live in their own table, populated by a scrape of
          // MFL's commissioner-only report rather than by rotchist_mfl_ingest
          // (see includes/trade-offers.php). Guarded so the rest of the
          // records hub still renders on an install where that table hasn't
          // been created or ingested yet.
          // Hard-isolated: this panel renders BEFORE the tab-switching
          // <script> at the foot of the page, so any fatal in here stops
          // output and takes every other tab's button down with it -- the
          // whole records hub reads as broken. Catching Throwable keeps a
          // failure contained to this one panel.
          require_once __DIR__ . '/../includes/trade-offers.php';
          if (rotc_trade_offers_available($db)) {
              try {
                  rotc_trade_offers_render(rotc_trade_offers_data($db));
              } catch (Throwable $e) {
                  echo '<h3>The Trade Market</h3>';
                  echo '<p>Trade offer stats are temporarily unavailable.</p>';
                  error_log('trade-offers panel: ' . $e->getMessage());
              }
          } else {
              echo '<h3>The Trade Market</h3>';
              echo '<p>Trade offer history hasn\'t been loaded yet. Create '
                 . 'the table from <code>sql/rotchist_trade_offers.sql</code>, '
                 . 'then run <code>tools/trade_offers_backfill.py</code> '
                 . 'followed by <code>tools/trade_offers_ingest.php</code>.</p>';
          }
          ?>
        </div>

      </div>
    </div>

    <script>
    (function () {
      var buttons = document.querySelectorAll('.rotc-history-nav button');
      buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
          buttons.forEach(function (b) { b.classList.remove('active'); });
          document.querySelectorAll('.rotc-history-panel').forEach(function (p) { p.hidden = true; });
          btn.classList.add('active');
          document.getElementById(btn.dataset.target).hidden = false;
          // Keep the URL's #tab in step, so a form submit or reload from
          // this tab comes back to it instead of an older #tab.
          if (window.history && history.replaceState) history.replaceState(null, '', '#' + btn.dataset.target);
        });
      });
      // Deep links like #hist-players open that tab. Compared as plain
      // strings: the hash is user-controlled, never build a selector from it.
      var hashTarget = location.hash.slice(1);
      buttons.forEach(function (b) { if (hashTarget && b.dataset.target === hashTarget) b.click(); });
      // The Records mega menu links straight to tabs (#hist-h2h etc.).
      // Clicking one while already on this page only changes the hash, no
      // reload, so switch tabs on hashchange too and close the open menu.
      function closeNav() {
        document.querySelectorAll('.rotc-nav .rotc-toggle, .rotc-nav .rotc-burger').forEach(function (c) { c.checked = false; });
      }
      window.addEventListener('hashchange', function () {
        var t = location.hash.slice(1);
        buttons.forEach(function (b) { if (t && b.dataset.target === t) b.click(); });
        closeNav();
      });
      // Tapping the link for the tab already showing changes nothing (no
      // hashchange), so close the menu on any same-page nav link too.
      document.querySelectorAll('.rotc-nav a[href*="#"]').forEach(function (a) {
        a.addEventListener('click', function () {
          if (a.pathname === location.pathname && a.hash === location.hash) closeNav();
        });
      });
      var posButtons = document.querySelectorAll('.rotc-pos-filter button');
      posButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
          posButtons.forEach(function (b) { b.classList.toggle('active', b === btn); });
          document.querySelectorAll('.rotc-pos-block').forEach(function (blk) { blk.hidden = blk.dataset.pos !== btn.dataset.pos; });
        });
      });
    })();
    </script>

    <?php endif; ?>
  </main>
</div>

<?php include __DIR__ . '/../templates/footer.php'; ?>
