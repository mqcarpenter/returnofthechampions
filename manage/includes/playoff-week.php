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

const ROTC_PW_DAY_DREAM_ID = '2';

/**
 * Which bracket each of $week's games belongs to, for labelling the
 * Gameday page. Keyed by the two franchise ids sorted and joined with
 * "|" (so away/home order doesn't matter) => [
 *   'bracket' => '1' (Championship) | '2' (Day Dream Believers) | '3' (Toilet Bowl),
 *   'name'    => the bracket's MFL name,
 *   'round'   => 'Quarterfinal' | 'Semifinal' | 'Final' | 'Round N' | '' (one-round bracket),
 * ]. Empty outside the playoffs or if MFL can't be reached.
 */
function rotc_playoff_game_labels(int $week): array {
    if ($week <= 0) return [];
    $list = mfl_cached_get('playoffBrackets', 3600, []);
    $out = [];
    foreach (mfl_normalize_list($list['playoffBrackets']['playoffBracket'] ?? null) as $b) {
        $id = (string) ($b['id'] ?? '');
        if ($id === '') continue;
        $detail = mfl_cached_get('playoffBracket', 600, ['BRACKET_ID' => $id]);
        $rounds = mfl_normalize_list($detail['playoffBracket']['playoffRound'] ?? null);
        $weeks = array_values(array_unique(array_map(fn($r) => (int) ($r['week'] ?? 0), $rounds)));
        sort($weeks);
        foreach ($rounds as $r) {
            if ((int) ($r['week'] ?? 0) !== $week) continue;
            $fromEnd = count($weeks) - 1 - (int) array_search($week, $weeks, true);
            $round = count($weeks) < 2 ? '' : (['Final', 'Semifinal', 'Quarterfinal'][$fromEnd] ?? 'Round ' . (count($weeks) - $fromEnd));
            foreach (mfl_normalize_list($r['playoffGame'] ?? null) as $g) {
                $a = (string) ($g['away']['franchise_id'] ?? '');
                $h = (string) ($g['home']['franchise_id'] ?? '');
                if ($a === '' || $h === '') continue;
                $out[rotc_pair_key($a, $h)] = ['bracket' => $id, 'name' => trim((string) ($b['name'] ?? '')), 'round' => $round];
            }
        }
    }
    return $out;
}

function rotc_pair_key(string $a, string $b): string {
    return strcmp($a, $b) <= 0 ? "$a|$b" : "$b|$a";
}

/** The Toilet Bowl's urinal cake (drawn here, not a photo). $gradId must be unique on the page. */
function rotc_urinal_cake_svg(string $class, string $gradId = 'pwCakeG'): string {
    $holes = '';
    // The little grid of holes (offset every other row), kept inside the top ellipse.
    for ($row = 0; $row < 6; $row++) {
        $y = 33 + $row * 11;
        for ($col = 0; $col < 9; $col++) {
            $x = 12 + $col * 12 + ($row % 2 ? 6 : 0);
            $dx = ($x - 60) / 46; $dy = ($y - 60) / 33;
            if ($dx * $dx + $dy * $dy > 1) continue;
            $holes .= '<circle cx="' . $x . '" cy="' . $y . '" r="2.6" fill="#B84A80" opacity=".75"/>';
        }
    }
    $g = htmlspecialchars($gradId);
    return '<svg class="' . htmlspecialchars($class) . '" viewBox="0 0 120 120" role="img" aria-label="Urinal cake">'
        . '<defs><radialGradient id="' . $g . '" cx="40%" cy="35%" r="70%">'
        . '<stop offset="0" stop-color="#FFD3E6"/><stop offset=".6" stop-color="#F48FBF"/><stop offset="1" stop-color="#D9649E"/>'
        . '</radialGradient></defs>'
        . '<ellipse cx="60" cy="68" rx="52" ry="40" fill="#C2558B"/>'
        . '<ellipse cx="60" cy="60" rx="52" ry="40" fill="url(#' . $g . ')"/>'
        . $holes
        . '<ellipse cx="42" cy="42" rx="14" ry="6" fill="#fff" opacity=".35" transform="rotate(-20 42 42)"/>'
        . '</svg>';
}
