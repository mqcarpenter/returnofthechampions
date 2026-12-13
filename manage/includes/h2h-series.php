<?php
/**
 * h2h-series.php
 * All-time head-to-head details for league matchups. Shared by
 * gameday.php (one line under each matchup) and anything else that wants
 * the same "X leads 7-4 · last met ..." text.
 *
 * Read-only: every query is a prepared SELECT against the rotchist_ tables.
 * The functions throw PDOException on DB errors; callers decide what to do
 * on failure (gameday wraps them in try/catch and renders without them).
 */

/**
 * Series details for each [awayMflId, homeMflId] pair.
 *
 * @param PDO   $db     read-only rotchist connection (rotchist_db())
 * @param int   $season season the MFL ids and standings belong to (MFL_YEAR)
 * @param array $pairs  list of [awayMflId, homeMflId], MFL ids as strings ("0005")
 * @return array keyed by "$awayMflId|$homeMflId" => details:
 *   a_id, b_id          stable rotchist_franchises ids (ints)
 *   a_name, b_name      franchise names
 *   a_rec, b_rec        this season's record ("4-2" / "4-2-1") or null
 *   a_wins, b_wins, ties all-time series counts
 *   last                most recent meeting or null:
 *                       season, week, playoff (0/1), a, b (scores)
 * Pairs whose ids cannot be resolved are left out.
 * $excludeWeek: leave out this season's game(s) in that week (the matchup
 * being shown), so it isn't counted or cited as the "last meeting".
 */
function rotc_h2h_series(PDO $db, int $season, array $pairs, ?int $excludeWeek = null): array {
    $out = [];
    if (!$pairs) return $out;

    // MFL franchise id -> stable franchise id. If this season has no
    // franchise rows yet (offseason, not ingested), use the latest season on
    // record, the same fallback the history page uses.
    $idMap = rotc_h2h_franchise_map($db, $season);
    if (!$idMap) {
        $st = $db->prepare("SELECT MAX(season) FROM rotchist_mfl_franchises WHERE franchise_id IS NOT NULL");
        $st->execute();
        $latest = (int) $st->fetchColumn();
        if ($latest) $idMap = rotc_h2h_franchise_map($db, $latest);
    }

    // This season's records, keyed by MFL id.
    $recMap = [];
    $st = $db->prepare("SELECT franchise_mfl_id, wins, losses, ties FROM rotchist_mfl_standings WHERE season = :s");
    $st->execute(['s' => $season]);
    foreach ($st->fetchAll() as $r) {
        $recMap[(string) $r['franchise_mfl_id']] = (int) $r['wins'] . '-' . (int) $r['losses']
            . ((int) $r['ties'] ? '-' . (int) $r['ties'] : '');
    }

    $nameStmt = $db->prepare("SELECT current_name FROM rotchist_franchises WHERE id = :id");
    $seriesStmt = $db->prepare("
        SELECT season, week, is_playoff, franchise1_id, franchise1_score, franchise2_score
        FROM rotchist_mfl_games
        WHERE ((franchise1_id = :a1 AND franchise2_id = :b1) OR (franchise1_id = :b2 AND franchise2_id = :a2))
          AND franchise1_score IS NOT NULL AND franchise2_score IS NOT NULL
          AND NOT (season = :xs AND week = :xw)
        ORDER BY season DESC, week DESC
    ");

    foreach ($pairs as $pair) {
        $awayMfl = (string) ($pair[0] ?? '');
        $homeMfl = (string) ($pair[1] ?? '');
        $aId = $idMap[$awayMfl] ?? null;
        $bId = $idMap[$homeMfl] ?? null;
        if (!$aId || !$bId) continue;

        $seriesStmt->execute(['a1' => $aId, 'b1' => $bId, 'a2' => $aId, 'b2' => $bId,
                              'xs' => $season, 'xw' => $excludeWeek ?? -1]);
        $aW = 0; $bW = 0; $t = 0; $last = null;
        foreach ($seriesStmt->fetchAll() as $g) {
            $aIsF1 = (int) $g['franchise1_id'] === (int) $aId;
            $as = (float) ($aIsF1 ? $g['franchise1_score'] : $g['franchise2_score']);
            $bs = (float) ($aIsF1 ? $g['franchise2_score'] : $g['franchise1_score']);
            if ($as > $bs) $aW++; elseif ($bs > $as) $bW++; else $t++;
            // Rows are newest first, so the first one is the last meeting.
            if ($last === null) {
                $last = ['season' => (int) $g['season'], 'week' => (int) $g['week'],
                         'playoff' => (int) $g['is_playoff'], 'a' => $as, 'b' => $bs];
            }
        }
        $seriesStmt->closeCursor();

        $out[$awayMfl . '|' . $homeMfl] = [
            'a_id' => (int) $aId, 'b_id' => (int) $bId,
            'a_name' => rotc_h2h_franchise_name($nameStmt, (int) $aId),
            'b_name' => rotc_h2h_franchise_name($nameStmt, (int) $bId),
            'a_rec' => $recMap[$awayMfl] ?? null, 'b_rec' => $recMap[$homeMfl] ?? null,
            'a_wins' => $aW, 'b_wins' => $bW, 'ties' => $t, 'last' => $last,
        ];
    }
    return $out;
}

/**
 * Plain-text series line for one entry from rotc_h2h_series(), e.g.
 * "Alpha leads 7-4 · last met 2024 playoffs wk 15 (123.4-110.2)",
 * "Series tied 3-3" or "First meeting". Same wording as the history page.
 */
function rotc_h2h_series_text(array $s): string {
    $games = $s['a_wins'] + $s['b_wins'] + $s['ties'];
    if ($games === 0) return 'First meeting';

    $tieTxt = $s['ties'] ? '-' . $s['ties'] : '';
    if ($s['a_wins'] === $s['b_wins']) {
        $series = 'Series tied ' . $s['a_wins'] . '-' . $s['b_wins'] . $tieTxt;
    } elseif ($s['a_wins'] > $s['b_wins']) {
        $series = $s['a_name'] . ' leads ' . $s['a_wins'] . '-' . $s['b_wins'] . $tieTxt;
    } else {
        $series = $s['b_name'] . ' leads ' . $s['b_wins'] . '-' . $s['a_wins'] . $tieTxt;
    }
    $l = $s['last'];
    if ($l) {
        $series .= ' · last met ' . $l['season'] . ($l['playoff'] ? ' playoffs' : '') . ' wk ' . $l['week']
            . ' (' . number_format($l['a'], 1) . '-' . number_format($l['b'], 1) . ')';
    }
    return $series;
}

function rotc_h2h_franchise_map(PDO $db, int $season): array {
    $st = $db->prepare("SELECT mfl_franchise_id, franchise_id FROM rotchist_mfl_franchises WHERE season = :s AND franchise_id IS NOT NULL");
    $st->execute(['s' => $season]);
    $map = [];
    foreach ($st->fetchAll() as $r) {
        $map[(string) $r['mfl_franchise_id']] = (int) $r['franchise_id'];
    }
    return $map;
}

function rotc_h2h_franchise_name(PDOStatement $stmt, int $id): string {
    $stmt->execute(['id' => $id]);
    $name = $stmt->fetchColumn();
    $stmt->closeCursor();
    return ($name !== false && $name !== null && $name !== '') ? (string) $name : 'Franchise #' . $id;
}
