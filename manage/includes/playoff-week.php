<?php
/**
 * includes/playoff-week.php
 * Front-page Playoffs card data (templates/playoff-week.php):
 *   - the ROTC Championship as a full March-Madness-style tree (both
 *     halves feeding the final, trophy in the middle), and
 *   - the Toilet Bowl's game(s) for the current playoff week.
 * The Day Dream Believers consolation bracket is deliberately left off
 * the front page (Matteo, 2026-12-15: it only matters for scoring).
 *
 * MFL fills each side of TYPE=playoffBracket with franchise_id once the
 * round before it is final (seed-only before the regular season ends,
 * "winner_of_game" for rounds still waiting). A side's "points" stay
 * blank until that week is scored, so games in the current week take
 * their score from liveScoring instead.
 */

const ROTC_PW_CHAMPIONSHIP_ID = '1';
const ROTC_PW_TOILET_BOWL_ID  = '3';

/** One bracket game resolved for display. $live is fid => score for $liveWeek. */
function rotc_pw_game(array $g, int $week, array $franchises, array $live, int $liveWeek): array {
    $sides = [];
    foreach (['away', 'home'] as $k) {
        $s = $g[$k] ?? [];
        $fid = (string) ($s['franchise_id'] ?? '');
        $pts = (string) ($s['points'] ?? '');
        if ($pts === '' && $fid !== '' && $week === $liveWeek && isset($live[$fid])) $pts = (string) $live[$fid];
        $f = $franchises[$fid] ?? null;
        $sides[$k] = [
            'fid'    => $fid,
            'name'   => $f['name'] ?? ($fid !== '' ? $fid : 'TBD'),
            'abbrev' => $f['abbrev'] ?? ($fid !== '' ? $fid : 'TBD'),
            'seed'   => $s['seed'] ?? null,
            'from'   => $s['winner_of_game'] ?? null,
            'score'  => $pts !== '' ? (float) $pts : null,
            'won'    => null,
        ];
    }
    // Final only when MFL itself has scored both sides.
    $final = ($g['away']['points'] ?? '') !== '' && ($g['home']['points'] ?? '') !== '';
    if ($final && $sides['away']['score'] !== $sides['home']['score']) {
        $awayWon = $sides['away']['score'] > $sides['home']['score'];
        $sides['away']['won'] = $awayWon;
        $sides['home']['won'] = !$awayWon;
    }
    // Not kicked off yet: liveScoring reports 0.00 for both.
    if (!$final && !$sides['away']['score'] && !$sides['home']['score']) {
        $sides['away']['score'] = $sides['home']['score'] = null;
    }
    // Top row = better seed when both are seeded, else home first.
    $top = 'home';
    if ($sides['away']['seed'] !== null && $sides['home']['seed'] !== null
        && (int) $sides['away']['seed'] < (int) $sides['home']['seed']) $top = 'away';
    $bottom = $top === 'home' ? 'away' : 'home';

    return [
        'id'     => (string) ($g['game_id'] ?? ''),
        'week'   => $week,
        'final'  => $final,
        'live'   => !$final && $sides['away']['score'] !== null,
        'sides'  => [$sides[$top], $sides[$bottom]],
        'feeds'  => array_values(array_filter([$sides['away']['from'], $sides['home']['from']])),
    ];
}

/**
 * Returns null when there's no playoff week to show, else [
 *   'week'     => current playoff week,
 *   'champ'    => null | ['name', 'title', 'final' => game, 'left' => columns, 'right' => columns, 'champion' => side|null],
 *   'toilet'   => null | ['name', 'title', 'games' => [game...]],
 * ]. 'left'/'right' are columns from the outside in; each column is a list
 * of groups (the 1-2 games feeding one game in the next column).
 */
function rotc_playoff_week(): ?array {
    $list = mfl_cached_get('playoffBrackets', 3600, []);
    $meta = [];
    foreach (mfl_normalize_list($list['playoffBrackets']['playoffBracket'] ?? null) as $b) $meta[$b['id']] = $b;
    if (!$meta) return null;

    $rounds = [];
    foreach ([ROTC_PW_CHAMPIONSHIP_ID, ROTC_PW_TOILET_BOWL_ID] as $id) {
        if (!isset($meta[$id])) continue;
        $detail = mfl_cached_get('playoffBracket', 600, ['BRACKET_ID' => $id]);
        $rounds[$id] = mfl_normalize_list($detail['playoffBracket']['playoffRound'] ?? null);
    }

    // A cached copy saved before MFL seeded the teams (seed but no
    // franchise_id) can outlive its TTL: mfl_cached_get serves the stale
    // file whenever a refresh fails. Seen live 2026-12-15: the
    // Championship came back all "?" while the Toilet Bowl had its teams.
    // Once ANY bracket has teams the regular season is over, so a
    // seed-only bracket is stale: force one uncached re-fetch.
    $seedOnly = fn(array $rs): bool => (bool) array_filter($rs, function ($r) {
        foreach (mfl_normalize_list($r['playoffGame'] ?? null) as $g) {
            foreach (['away', 'home'] as $k) {
                if (isset($g[$k]['seed']) && empty($g[$k]['franchise_id'])) return true;
            }
        }
        return false;
    });
    if (array_filter($rounds, fn($rs) => !$seedOnly($rs))) {
        foreach ($rounds as $id => $rs) {
            if (!$seedOnly($rs)) continue;
            $detail = mfl_cached_get('playoffBracket', 0, ['BRACKET_ID' => $id]);
            $rounds[$id] = mfl_normalize_list($detail['playoffBracket']['playoffRound'] ?? null) ?: $rs;
        }
    }

    // Current week: the latest round where some game has BOTH teams set.
    // MFL fills a round's teams only once the round before it is final,
    // so this flips to next week's matchups the moment this week is
    // scored, and stays hidden before the regular season ends.
    // rotc_current_nfl_week() isn't used: it lags (it still read 14 on
    // the Tuesday before Week 15).
    $week = 0;
    foreach ($rounds as $rs) {
        foreach ($rs as $r) {
            foreach (mfl_normalize_list($r['playoffGame'] ?? null) as $g) {
                if (!empty($g['away']['franchise_id']) && !empty($g['home']['franchise_id'])) {
                    $week = max($week, (int) ($r['week'] ?? 0));
                }
            }
        }
    }
    if (!$week) return null;

    // Live scores for the week: matchup[] holds the games, top-level
    // franchise[] holds teams on a bye.
    $live = [];
    $liveRaw = mfl_cached_get('liveScoring', 120, ['W' => $week]);
    foreach (mfl_normalize_list($liveRaw['liveScoring']['matchup'] ?? null) as $m) {
        foreach (mfl_normalize_list($m['franchise'] ?? null) as $f) {
            if (!empty($f['id'])) $live[$f['id']] = $f['score'] ?? null;
        }
    }

    $franchises = mfl_franchises();
    $games = [];   // bracket id => game id => game
    foreach ($rounds as $id => $rs) {
        foreach ($rs as $r) {
            $rw = (int) ($r['week'] ?? 0);
            foreach (mfl_normalize_list($r['playoffGame'] ?? null) as $g) {
                $pg = rotc_pw_game($g, $rw, $franchises, $live, $week);
                $games[$id][$pg['id']] = $pg;
            }
        }
    }

    $out = ['week' => $week, 'champ' => null, 'toilet' => null];

    // Championship tree: start at the last round's game; its two feeder
    // games root the left and right halves.
    $cg = $games[ROTC_PW_CHAMPIONSHIP_ID] ?? [];
    if ($cg) {
        $final = null;
        foreach ($cg as $g) if (!$final || $g['week'] > $final['week']) $final = $g;
        $feeds = $final['feeds'];
        sort($feeds, SORT_NUMERIC);
        $half = function (?string $rootId) use ($cg): array {
            // Breadth-first from the root outward, grouping each game's
            // feeders together; returned outside-in for rendering.
            $cols = [];
            $level = $rootId !== null && isset($cg[$rootId]) ? [[$cg[$rootId]]] : [];
            while ($level) {
                $cols[] = $level;
                $next = [];
                foreach ($level as $group) {
                    foreach ($group as $g) {
                        $f = $g['feeds'];
                        sort($f, SORT_NUMERIC);
                        $kids = array_values(array_filter(array_map(fn($id) => $cg[$id] ?? null, $f)));
                        if ($kids) $next[] = $kids;
                    }
                }
                $level = $next;
            }
            return array_reverse($cols);
        };
        $champion = null;
        foreach ($final['sides'] as $s) if ($s['won'] === true) $champion = $s;
        $out['champ'] = [
            'name'     => $meta[ROTC_PW_CHAMPIONSHIP_ID]['name'] ?? 'ROTC Championship',
            'title'    => $meta[ROTC_PW_CHAMPIONSHIP_ID]['bracketWinnerTitle'] ?? '',
            'final'    => $final,
            'left'     => $half($feeds[0] ?? null),
            'right'    => $half($feeds[1] ?? null),
            'champion' => $champion,
        ];
    }

    // Toilet Bowl: just this week's game(s).
    $tg = array_values(array_filter($games[ROTC_PW_TOILET_BOWL_ID] ?? [], fn($g) => $g['week'] === $week));
    if ($tg) {
        $out['toilet'] = [
            'name'  => $meta[ROTC_PW_TOILET_BOWL_ID]['name'] ?? 'Toilet Bowl',
            'title' => $meta[ROTC_PW_TOILET_BOWL_ID]['bracketWinnerTitle'] ?? '',
            'games' => $tg,
        ];
    }

    return ($out['champ'] || $out['toilet']) ? $out : null;
}
