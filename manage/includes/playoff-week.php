<?php
/**
 * includes/playoff-week.php
 * Front-page "Playoffs" card data: every MFL playoff bracket's games for
 * one week (Championship, Day Dream Believers, Toilet Bowl...), with the
 * real franchises, seeds and scores.
 *
 * Once the regular season ends MFL fills each seeded side of
 * TYPE=playoffBracket with franchise_id (before that it's seed-only, and
 * later rounds stay "winner_of_game" until the earlier game is final).
 * The bracket's own "points" stay blank until the week is scored, so
 * while games are in progress the score comes from liveScoring instead.
 *
 * A franchise in the bracket's later rounds that has no game this week
 * is on a bye; those are listed so a 6-team bracket's top seeds don't
 * just vanish from the card.
 */

/**
 * $week null = auto-detect (see below). Returns null when there's no
 * playoff week to show, else
 * ['week' => int, 'brackets' => [[
 *     'id', 'name', 'title',
 *     'games' => [['id', 'final' => bool, 'sides' => [[fid, name, seed, score|null, won|null] x2]]],
 *     'byes'  => [[fid, name, seed]],
 * ]]]
 */
function rotc_playoff_week(?int $week = null): ?array {
    $list = mfl_cached_get('playoffBrackets', 3600, []);
    $brackets = mfl_normalize_list($list['playoffBrackets']['playoffBracket'] ?? null);
    if (!$brackets) return null;

    $franchises = mfl_franchises();

    $roundsById = [];
    foreach ($brackets as $b) {
        $detail = mfl_cached_get('playoffBracket', 600, ['BRACKET_ID' => $b['id']]);
        $roundsById[$b['id']] = mfl_normalize_list($detail['playoffBracket']['playoffRound'] ?? null);
    }

    // No week given: the latest round where some game has BOTH teams set.
    // MFL fills a round's teams only once the round before it is final,
    // so this flips to next week's matchups the moment this week is
    // scored, and stays hidden before the regular season ends (seeds
    // without franchises). rotc_current_nfl_week() isn't used because it
    // lags: it still read 14 on the Tuesday before Week 15.
    if ($week === null) {
        foreach ($roundsById as $rounds) {
            foreach ($rounds as $r) {
                foreach (mfl_normalize_list($r['playoffGame'] ?? null) as $g) {
                    if (!empty($g['away']['franchise_id']) && !empty($g['home']['franchise_id'])) {
                        $week = max((int) $week, (int) ($r['week'] ?? 0));
                    }
                }
            }
        }
        if (!$week) return null;
    }

    // Live scores for the week: playoff weeks put games under matchup[]
    // and bye teams under a top-level franchise[].
    $live = [];
    $liveRaw = mfl_cached_get('liveScoring', 120, ['W' => $week]);
    $ls = $liveRaw['liveScoring'] ?? [];
    foreach (mfl_normalize_list($ls['matchup'] ?? null) as $m) {
        foreach (mfl_normalize_list($m['franchise'] ?? null) as $f) {
            if (!empty($f['id'])) $live[$f['id']] = $f['score'] ?? null;
        }
    }

    $out = [];
    foreach ($brackets as $b) {
        $rounds = $roundsById[$b['id']] ?? [];

        $games = [];
        $playing = [];
        $seedsLater = [];   // seeded franchises entering in a later round
        foreach ($rounds as $r) {
            $rw = (int) ($r['week'] ?? 0);
            foreach (mfl_normalize_list($r['playoffGame'] ?? null) as $g) {
                if ($rw === $week) {
                    $sides = [];
                    foreach (['away', 'home'] as $k) {
                        $s = $g[$k] ?? [];
                        $fid = (string) ($s['franchise_id'] ?? '');
                        $pts = (string) ($s['points'] ?? '');
                        if ($pts === '' && $fid !== '' && isset($live[$fid])) $pts = (string) $live[$fid];
                        if ($fid !== '') $playing[$fid] = true;
                        $sides[] = [
                            'fid'   => $fid,
                            'name'  => $fid !== '' ? ($franchises[$fid]['name'] ?? $fid)
                                     : (isset($s['winner_of_game']) ? 'Winner of Game ' . $s['winner_of_game'] : 'TBD'),
                            'seed'  => $s['seed'] ?? null,
                            'score' => $pts !== '' ? (float) $pts : null,
                            'won'   => null,
                        ];
                    }
                    // Final only when MFL itself has scored both sides.
                    $final = ($g['away']['points'] ?? '') !== '' && ($g['home']['points'] ?? '') !== '';
                    // Not kicked off yet: liveScoring reports 0.00 for both.
                    if (!$final && !$sides[0]['score'] && !$sides[1]['score']) {
                        $sides[0]['score'] = $sides[1]['score'] = null;
                    }
                    if ($final && $sides[0]['score'] !== $sides[1]['score']) {
                        $awayWon = $sides[0]['score'] > $sides[1]['score'];
                        $sides[0]['won'] = $awayWon;
                        $sides[1]['won'] = !$awayWon;
                    }
                    $games[] = ['id' => $g['game_id'] ?? '', 'final' => $final, 'sides' => $sides];
                } elseif ($rw > $week) {
                    foreach (['away', 'home'] as $k) {
                        $fid = (string) ($g[$k]['franchise_id'] ?? '');
                        if ($fid !== '' && isset($g[$k]['seed'])) $seedsLater[$fid] = $g[$k]['seed'];
                    }
                }
            }
        }
        if (!$games) continue;

        $byes = [];
        foreach ($seedsLater as $fid => $seed) {
            if (isset($playing[$fid])) continue;
            $byes[] = ['fid' => $fid, 'name' => $franchises[$fid]['name'] ?? $fid, 'seed' => $seed];
        }
        usort($byes, fn($a, $b) => (int) $a['seed'] <=> (int) $b['seed']);

        $out[] = [
            'id'    => $b['id'],
            'name'  => $b['name'] ?? 'Playoffs',
            'title' => $b['bracketWinnerTitle'] ?? '',
            'games' => $games,
            'byes'  => $byes,
        ];
    }

    return $out ? ['week' => $week, 'brackets' => $out] : null;
}
