<?php
/**
 * includes/mfl-api.php
 * Shared MFL API fetch + file-cache helpers, pulled out of
 * api/matchup-ticker.php so standings.php, gameday.php, and anything
 * else that needs MFL data can reuse the same fetch/cache logic
 * instead of each re-implementing it.
 *
 * Requires config.php to already be loaded (MFL_LEAGUE_ID, MFL_YEAR,
 * MFL_API_KEY, MFL_USER_AGENT constants) — see api/matchup-ticker.php
 * for the standard config-loading pattern every entry point uses.
 *
 * Cache TTLs are chosen per call site, not hardcoded here — a
 * standings page might cache leagueStandings for 5 minutes, while
 * liveScoring on gameday wants a much shorter TTL.
 */

/**
 * Internal cache directory + key helpers shared by mfl_cached_get_year(),
 * mfl_prefetch(), and derived-map caches.
 */
function mfl_cache_dir(): string {
    static $dir = null;
    if ($dir === null) {
        $dir = sys_get_temp_dir() . '/rotc-mfl-cache';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
    }
    return $dir;
}

function mfl_cache_key(string $type, int $year, array $params = [], bool $includeLeague = true): string {
    // Params affect the response shape (e.g. POOLTYPE, W, ALL) so they
    // need to be part of the cache key, not just the request type.
    // Exact same key format preserved so pre-existing cached files (including
    // stale league fallbacks) remain 100% compatible.
    return $type . '-' . MFL_LEAGUE_ID . '-' . $year . '-' . ($includeLeague ? 'L' : 'noL') . '-' . md5(serialize($params));
}

/**
 * In-memory request-level cache backing mfl_cached_get_year() and
 * mfl_prefetch(), avoiding repeated file_get_contents() + json_decode()
 * for the same endpoint within a single PHP request.
 */
function &mfl_request_cache(): array {
    static $cache = [];
    return $cache;
}

/**
 * Fast derived-data cache using PHP serialize/unserialize (significantly
 * faster than json_decode on large associative maps like player indexes
 * and season rank maps) + request-level in-memory caching.
 */
function &rotc_derived_mem_cache(): array {
    static $mem = [];
    return $mem;
}

function rotc_derived_cache_get(string $key, int $ttlSeconds) {
    $mem = &rotc_derived_mem_cache();
    if ($ttlSeconds > 0 && array_key_exists($key, $mem)) {
        return $mem[$key];
    }
    $file = mfl_cache_dir() . '/derived-' . $key . '.ser';
    if ($ttlSeconds > 0 && is_file($file) && (time() - filemtime($file)) < $ttlSeconds) {
        $raw = @file_get_contents($file);
        if ($raw !== false && $raw !== '') {
            $val = @unserialize($raw, ['allowed_classes' => false]);
            if ($val !== false || $raw === 'b:0;') {
                $mem[$key] = $val;
                return $val;
            }
        }
    }
    return null;
}

function rotc_derived_cache_set(string $key, $value): void {
    $mem = &rotc_derived_mem_cache();
    $mem[$key] = $value;
    $file = mfl_cache_dir() . '/derived-' . $key . '.ser';
    $tmp  = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, serialize($value), LOCK_EX) !== false) {
        @rename($tmp, $file);
    }
}

/**
 * Cached league host (e.g. "https://www42.myfantasyleague.com") read from
 * an already-cached TYPE=league payload WITHOUT triggering any network
 * request. Lets league-scoped mfl_fetch() / mfl_prefetch() calls skip the
 * 302 redirect + extra DNS/TCP/TLS roundtrip through api.myfantasyleague.com.
 */
function mfl_known_league_host(int $year): ?string {
    static $hosts = [];
    if (array_key_exists($year, $hosts)) return $hosts[$year];

    $key = mfl_cache_key('league', $year, [], true);
    $mem = &mfl_request_cache();
    $league = $mem[$key] ?? null;
    if ($league === null) {
        $file = mfl_cache_dir() . '/' . $key . '.json';
        if (is_file($file)) {
            $decoded = json_decode((string) @file_get_contents($file), true);
            if (is_array($decoded)) $league = $decoded;
        }
    }
    $base = $league['league']['baseURL'] ?? null;
    if (is_string($base) && preg_match('#^https://[a-z0-9.-]+\.myfantasyleague\.com/?$#i', $base)) {
        $hosts[$year] = rtrim($base, '/');
    } else {
        $hosts[$year] = null;
    }
    return $hosts[$year];
}

function mfl_build_export_url(string $type, array $params, bool $includeLeague, int $year, bool $allowDirectHost = true): string {
    $base = ['TYPE' => $type, 'JSON' => 1, 'APIKEY' => MFL_API_KEY];
    if ($includeLeague) $base['L'] = MFL_LEAGUE_ID;
    $query = http_build_query(array_merge($base, $params));
    $host = 'https://api.myfantasyleague.com';
    if ($includeLeague && $allowDirectHost && $type !== 'league') {
        $direct = mfl_known_league_host($year);
        if ($direct !== null) $host = $direct;
    }
    return $host . '/' . $year . '/export?' . $query;
}

function mfl_cached_get(string $type, int $ttlSeconds, array $params = [], bool $includeLeague = true, ?callable $isValid = null): ?array {
    return mfl_cached_get_year($type, (int) MFL_YEAR, $ttlSeconds, $params, $includeLeague, $isValid);
}

/**
 * Same as mfl_cached_get() but against an explicit year rather than the
 * current MFL_YEAR -- needed for things like a free agent's 2025 total
 * points shown on a 2026 page. Year is part of the cache key so a
 * prior-year lookup never collides with the current season's entry.
 *
 * $isValid (optional) is a caller-supplied sanity check on a FRESH
 * response, and exists because "no error key" does not mean "usable
 * data". Confirmed live 2026-09-05: an unauthorised TYPE=pool request
 * returns a perfectly well-formed payload -- every franchise node
 * present, week node present -- with the `game` arrays simply missing,
 * and no `error` key anywhere. mfl_fetch() therefore accepted it and
 * this function cached it, silently replacing a good copy with "you
 * have no picks" and rendering an owner's submitted pick sheet as
 * blank. When $isValid rejects a response it is neither returned nor
 * cached, and the stale copy is served instead -- the same fallback a
 * transport failure already gets.
 */
function mfl_cached_get_year(string $type, int $year, int $ttlSeconds, array $params = [], bool $includeLeague = true, ?callable $isValid = null): ?array {
    $cacheKey  = mfl_cache_key($type, $year, $params, $includeLeague);
    $mem       = &mfl_request_cache();
    if ($ttlSeconds > 0 && isset($mem[$cacheKey])) {
        return $mem[$cacheKey];
    }

    $cacheFile = mfl_cache_dir() . '/' . $cacheKey . '.json';
    if ($ttlSeconds > 0 && is_file($cacheFile) && (time() - filemtime($cacheFile)) < $ttlSeconds) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        // A copy that fails the validator (e.g. a week saved before MFL posted
        // its scores) is not served, even while it's "fresh": fetch again.
        if (is_array($cached) && ($isValid === null || $isValid($cached))) {
            $mem[$cacheKey] = $cached;
            return $cached;
        }
    }

    $data = mfl_fetch($type, $params, $includeLeague, $year);
    if ($data !== null && $isValid !== null && !$isValid($data)) {
        // Well-formed but not trustworthy -- see the note above. Treat it
        // exactly like a failed fetch rather than letting it overwrite
        // good data.
        $data = null;
    }
    if ($data !== null) {
        @file_put_contents($cacheFile, json_encode($data), LOCK_EX);
        $mem[$cacheKey] = $data;
    } elseif (is_file($cacheFile)) {
        // MFL call failed but we have a stale copy -- serve it rather than nothing.
        $stale = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($stale) && ($isValid === null || $isValid($stale))) {
            $mem[$cacheKey] = $stale;
            return $stale;
        }
    }
    return $data;
}

/**
 * Concurrently prefetch a batch of MFL API endpoints that are NOT already
 * fresh in memory or on disk. Subsequent mfl_cached_get()/mfl_cached_get_year()
 * calls for those same specs then hit memory in O(1).
 *
 * Each element of $requests:
 *   ['type' => string, 'ttl' => int, 'year' => ?int, 'params' => array,
 *    'includeLeague' => bool, 'isValid' => ?callable]
 */
function mfl_prefetch(array $requests, int $maxConcurrency = 4): void {
    if (!$requests) return;
    $mem = &mfl_request_cache();
    $dir = mfl_cache_dir();
    $now = time();

    $todo = [];
    foreach ($requests as $req) {
        $type          = (string) ($req['type'] ?? '');
        if ($type === '') continue;
        $year          = isset($req['year']) ? (int) $req['year'] : (int) MFL_YEAR;
        $ttl           = (int) ($req['ttl'] ?? 3600);
        $params        = (array) ($req['params'] ?? []);
        $includeLeague = array_key_exists('includeLeague', $req) ? (bool) $req['includeLeague'] : true;
        $isValid       = $req['isValid'] ?? null;

        $key = mfl_cache_key($type, $year, $params, $includeLeague);
        if (isset($todo[$key])) continue;
        if ($ttl > 0 && isset($mem[$key])) continue;

        $file = $dir . '/' . $key . '.json';
        if ($ttl > 0 && is_file($file) && ($now - filemtime($file)) < $ttl) {
            if ($isValid === null) continue;
            $fresh = json_decode((string) @file_get_contents($file), true);
            if (is_array($fresh) && $isValid($fresh)) continue;
        }
        $todo[$key] = [
            'key'           => $key,
            'file'          => $file,
            'type'          => $type,
            'year'          => $year,
            'params'        => $params,
            'includeLeague' => $includeLeague,
            'isValid'       => $isValid,
            'directUsed'    => ($includeLeague && $type !== 'league' && mfl_known_league_host($year) !== null),
        ];
    }

    if (!$todo) return;

    $chunks = array_chunk(array_values($todo), max(1, $maxConcurrency));
    foreach ($chunks as $batch) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($batch as $idx => $item) {
            $url = mfl_build_export_url($item['type'], $item['params'], $item['includeLeague'], $item['year'], true);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_ENCODING       => '',
                CURLOPT_USERAGENT      => MFL_USER_AGENT,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[$idx] = [$ch, $item];
        }

        $running = null;
        do {
            $mrc = curl_multi_exec($mh, $running);
            if ($running && $mrc === CURLM_OK) {
                curl_multi_select($mh, 0.2);
            }
        } while ($running > 0 && $mrc === CURLM_OK);

        $fallbacks = [];
        foreach ($handles as [$ch, $item]) {
            $body = curl_multi_getcontent($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);

            $data = null;
            if ($body !== false && $code === 200) {
                $decoded = json_decode((string) $body, true);
                if (is_array($decoded) && !isset($decoded['error'])) {
                    $data = $decoded;
                }
            }
            if ($data === null && $item['directUsed']) {
                // Retry via generic api.myfantasyleague.com in case league moved hosts.
                $fallbacks[] = $item;
                continue;
            }
            if ($data !== null && $item['isValid'] !== null && !$item['isValid']($data)) {
                $data = null;
            }
            if ($data !== null) {
                @file_put_contents($item['file'], json_encode($data), LOCK_EX);
                $mem[$item['key']] = $data;
            }
        }
        curl_multi_close($mh);

        // Fallback retry on generic host for any direct-host failure.
        foreach ($fallbacks as $item) {
            $data = mfl_fetch($item['type'], $item['params'], $item['includeLeague'], $item['year'], false);
            if ($data !== null && $item['isValid'] !== null && !$item['isValid']($data)) {
                $data = null;
            }
            if ($data !== null) {
                @file_put_contents($item['file'], json_encode($data), LOCK_EX);
                $mem[$item['key']] = $data;
            }
        }
    }
}

/**
 * $includeLeague controls whether 'L' (league id) is sent at all.
 * Most types need it (league, leagueStandings, rosters, freeAgents,
 * pool, survivorPool, ...). A handful of NFL-wide / player-database
 * types (injuries, players, playerRanks, adp, aav, topAdds, topDrops,
 * topStarters, topOwns, nflSchedule, nflByeWeeks, allRules,
 * playerProfile) are NOT league-scoped per MFL's own API docs, and
 * confirmed live: sending L on those makes api.myfantasyleague.com
 * redirect to the league's wwwXX host, which then rejects the request
 * ("must go to api.myfantasyleague.com") — a dead loop that comes back
 * as an {"error":...} payload instead of data. Pass false for those.
 */
function mfl_fetch(string $type, array $params = [], bool $includeLeague = true, ?int $year = null, bool $allowDirectHost = true): ?array {
    static $ch = null;
    $resolvedYear = $year ?? (int) MFL_YEAR;
    $usedDirect   = ($includeLeague && $allowDirectHost && $type !== 'league' && mfl_known_league_host($resolvedYear) !== null);
    $url          = mfl_build_export_url($type, $params, $includeLeague, $resolvedYear, $allowDirectHost);

    if ($ch === null) {
        $ch = curl_init();
    }
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => MFL_USER_AGENT,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
    ]);
    $body = curl_exec($ch);
    $ok   = $body !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;

    $data = null;
    if ($ok) {
        $decoded = json_decode((string) $body, true);
        if (is_array($decoded) && !isset($decoded['error'])) {
            $data = $decoded;
        }
    }
    if ($data === null && $usedDirect) {
        // League may have moved to another wwwXX host -- transparently fall back to api.myfantasyleague.com.
        return mfl_fetch($type, $params, $includeLeague, $resolvedYear, false);
    }
    return $data;
}

/* ---- INJURY STATUS ------------------------------------------
 * Lives here, in the data layer, rather than next to the rendering
 * helper: the live-scoring feed (api/live-wire.php) needs the status
 * without loading any of the player-name/photo rendering code, and
 * every entry point already requires this file. The matching display
 * helper is rotc_injury_tag() in includes/player-hover.php.
 *
 * Source is TYPE=injuries (league-agnostic, no L param). Confirmed
 * live 2026-09-01, week 1: 445 rows, and the statuses MFL actually
 * emits are Questionable, IR, IR-R, IR-PUP, IR-NFI, Out, Suspended,
 * RETIRED and Holdout -- NOT the tidy Q/D/O set you'd expect, which is
 * why the map below matches real strings and falls back rather than
 * assuming. Each row also carries `details` ("Hamstring") and
 * `exp_return` ("Sep 13, 2026").
 */

/**
 * [playerId => ['status'=>, 'details'=>, 'exp_return'=>]], cached for
 * the request AND on disk (30 min, same TTL the injury report uses).
 * Static so a page listing 200 players costs one fetch, not 200.
 */
function rotc_injury_map(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    if (!function_exists('mfl_cached_get')) return $map;
    $raw = mfl_cached_get('injuries', 1800, [], false);
    foreach (mfl_normalize_list($raw['injuries']['injury'] ?? null) as $inj) {
        if (empty($inj['id'])) continue;
        $map[(string) $inj['id']] = [
            'status'     => (string) ($inj['status'] ?? ''),
            'details'    => (string) ($inj['details'] ?? ''),
            'exp_return' => (string) ($inj['exp_return'] ?? ''),
        ];
    }
    return $map;
}

/**
 * Status string -> ['abbr' => 'IR', 'key' => 'ir'] for display.
 * 'key' drives the colour class (see .rotc-inj-* in mfl26.css):
 *   out  = red      -- not playing (Out, IR and its variants)
 *   warn = amber    -- might not play (Questionable, Doubtful)
 *   gone = grey     -- not a fantasy asset right now (Retired,
 *                      Suspended, Holdout) -- no game-day meaning, so
 *                      it must not read as urgent the way red does.
 * Anything unrecognised still gets a tag (first two letters, grey)
 * rather than vanishing -- MFL has added statuses before.
 */
function rotc_injury_badge(string $status): ?array {
    $s = strtoupper(trim($status));
    if ($s === '') return null;
    if ($s === 'QUESTIONABLE')        return ['abbr' => 'Q',   'key' => 'warn'];
    if ($s === 'DOUBTFUL')            return ['abbr' => 'D',   'key' => 'warn'];
    if ($s === 'PROBABLE')            return ['abbr' => 'P',   'key' => 'warn'];
    if ($s === 'OUT')                 return ['abbr' => 'O',   'key' => 'out'];
    if (strpos($s, 'IR') === 0)       return ['abbr' => 'IR',  'key' => 'out'];
    if ($s === 'PUP')                 return ['abbr' => 'PUP', 'key' => 'out'];
    if ($s === 'SUSPENDED')           return ['abbr' => 'SUS', 'key' => 'gone'];
    if ($s === 'RETIRED')             return ['abbr' => 'RET', 'key' => 'gone'];
    if ($s === 'HOLDOUT')             return ['abbr' => 'HO',  'key' => 'gone'];
    return ['abbr' => substr($s, 0, 2), 'key' => 'gone'];
}

/* ---- LEAGUE PLAYER CONTEXT ------------------------------------------
 * Three more enrichment maps in the same static-cached, request-scoped
 * style as rotc_injury_map() above -- powers the "real player data for
 * the league" fields on the hover card (includes/player-hover.php's
 * rotc_player_hover_span()), so every page using that shared widget
 * gets owner/season-total/position-rank/bye-week for free without each
 * page re-fetching it.
 */

/**
 * [playerId => franchise name] for every rostered player in THIS
 * league, via TYPE=rosters. A player with no entry is a free agent --
 * callers check isset() rather than relying on a sentinel value here,
 * same convention rotc_free_agent_ids() uses. Cached 30 min: ownership
 * changes with adds/drops/trades, not instantly, so this doesn't need
 * the short TTL a live-scoring feed would.
 */
function rotc_owner_map(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $franchises = mfl_franchises();
    $raw = mfl_cached_get('rosters', 1800);
    foreach (mfl_normalize_list($raw['rosters']['franchise'] ?? null) as $fr) {
        $name = $franchises[$fr['id']]['name'] ?? $fr['id'];
        foreach (mfl_normalize_list($fr['player'] ?? null) as $p) {
            if (!empty($p['id'])) $map[(string) $p['id']] = $name;
        }
    }
    return $map;
}

/**
 * [NFL team abbrev => bye week number], via TYPE=nflByeWeeks. Same
 * source/shape players/free-agents.php already builds inline; pulled
 * out here so the hover card can use it too without duplicating the
 * fetch. Cached 24h -- a bye week is fixed for the whole season.
 */
function rotc_bye_week_map(): array {
    static $map = null;
    if ($map !== null) return $map;
    $map = [];
    $raw = mfl_cached_get('nflByeWeeks', 86400, [], false);
    foreach (mfl_normalize_list($raw['nflByeWeeks']['team'] ?? null) as $t) {
        if (!empty($t['id'])) $map[(string) $t['id']] = (string) ($t['bye_week'] ?? '');
    }
    return $map;
}

/**
 * [playerId => ['total'=>float, 'rank'=>int, 'posCount'=>int]] -- this
 * season's (MFL_YEAR, W=YTD) total fantasy points and rank among every
 * OTHER player at the same position with a nonzero season total, league
 * scoring rules applied (same TYPE=playerScores this app always reads
 * points from -- never a raw/generic stat total).
 *
 * COUNT=3000 (not the ~100 MFL defaults to) and a second TYPE=players
 * call for position -- same two-step join players/top-performers.php
 * already does for its own table, just run once here and reused by
 * every hover card on the page instead of each page repeating it.
 * Cached 30 min, matching top-performers.php's own playerScores TTL.
 *
 * A player with no score yet this season (rookie pre-debut, etc.)
 * simply has no entry -- callers check isset().
 */
/**
 * Shared full-player-DB index ([playerId => playerRecord]), cached on disk
 * as a fast PHP-serialized map for 12h. Per MFL's own API documentation,
 * TYPE=players is updated at most once per day and should be fetched once
 * and reused locally rather than queried in per-page chunks.
 */
function rotc_all_players_map(?int $year = null, bool $details = true): array {
    static $mem = [];
    $y = $year ?? (int) MFL_YEAR;
    $cacheKey = 'players-map-' . $y . '-' . ($details ? 'det' : 'min');
    if (isset($mem[$cacheKey])) return $mem[$cacheKey];

    $ttl = ($y < (int) MFL_YEAR) ? 604800 : 43200;
    $cached = rotc_derived_cache_get($cacheKey, $ttl);
    if (is_array($cached) && $cached) {
        $mem[$cacheKey] = $cached;
        return $cached;
    }

    $params = $details ? ['DETAILS' => 1] : [];
    $raw = mfl_cached_get_year('players', $y, $ttl, $params, false);
    $map = [];
    foreach (mfl_normalize_list($raw['players']['player'] ?? null) as $p) {
        if (!empty($p['id'])) {
            $map[(string) $p['id']] = $p;
        }
    }
    if ($map) {
        rotc_derived_cache_set($cacheKey, $map);
    }
    $mem[$cacheKey] = $map;
    return $map;
}

/**
 * Compact [playerId => position] lookup derived from the shared full
 * player DB (tiny serialized cache, ~40 KB), avoiding 10+ chunked players
 * calls or re-parsing full player records when only positions are needed.
 */
function rotc_player_position_map(?int $year = null): array {
    static $mem = [];
    $y = $year ?? (int) MFL_YEAR;
    if (isset($mem[$y])) return $mem[$y];

    $cacheKey = 'player-pos-map-' . $y;
    $ttl = ($y < (int) MFL_YEAR) ? 604800 : 43200;
    $cached = rotc_derived_cache_get($cacheKey, $ttl);
    if (is_array($cached) && $cached) {
        $mem[$y] = $cached;
        return $cached;
    }

    // Prefer already-loaded detailed player DB if available, else minimal.
    $all = rotc_all_players_map($y, true);
    if (!$all) $all = rotc_all_players_map($y, false);
    $map = [];
    foreach ($all as $id => $p) {
        if (!empty($p['position'])) $map[$id] = (string) $p['position'];
    }
    if ($map) rotc_derived_cache_set($cacheKey, $map);
    $mem[$y] = $map;
    return $map;
}

/**
 * Resolve player records for a list of IDs from the shared full-DB index
 * (0 network calls on warm cache), falling back to parallel chunked
 * TYPE=players queries only for any IDs missing from the full DB.
 */
function rotc_resolve_players(array $ids, ?int $year = null, bool $details = true): array {
    if (!$ids) return [];
    $y = $year ?? (int) MFL_YEAR;
    $all = rotc_all_players_map($y, $details);
    $out = [];
    $missing = [];
    foreach ($ids as $id) {
        $sid = (string) $id;
        if ($sid === '') continue;
        if (isset($all[$sid])) {
            $out[$sid] = $all[$sid];
        } else {
            $missing[$sid] = true;
        }
    }
    if ($missing) {
        $chunks = array_chunk(array_keys($missing), 150);
        $reqs = [];
        foreach ($chunks as $chunk) {
            $params = ['PLAYERS' => implode(',', $chunk)];
            if ($details) $params['DETAILS'] = 1;
            $reqs[] = ['type' => 'players', 'year' => $y, 'ttl' => 3600, 'params' => $params, 'includeLeague' => false];
        }
        mfl_prefetch($reqs);
        foreach ($reqs as $req) {
            $resp = mfl_cached_get_year('players', $y, 3600, $req['params'], false);
            foreach (mfl_normalize_list($resp['players']['player'] ?? null) as $p) {
                if (!empty($p['id'])) $out[(string) $p['id']] = $p;
            }
        }
    }
    return $out;
}

function rotc_season_rank_map(): array {
    static $map = null;
    if ($map !== null) return $map;

    $year = (int) MFL_YEAR;
    $cacheKey = 'season-rank-map-' . MFL_LEAGUE_ID . '-' . $year;
    $cached = rotc_derived_cache_get($cacheKey, 1800);
    if (is_array($cached)) {
        $map = $cached;
        return $map;
    }

    $map = [];
    mfl_prefetch([
        ['type' => 'playerScores', 'year' => $year, 'ttl' => 1800, 'params' => ['W' => 'YTD', 'COUNT' => 3000], 'includeLeague' => true],
        ['type' => 'players', 'year' => $year, 'ttl' => 43200, 'params' => ['DETAILS' => 1], 'includeLeague' => false],
    ]);

    $raw = mfl_cached_get_year('playerScores', $year, 1800, ['W' => 'YTD', 'COUNT' => 3000]);
    $list = mfl_normalize_list($raw['playerScores']['playerScore'] ?? null);
    $scoreById = [];
    foreach ($list as $row) {
        if (empty($row['id']) || $row['score'] === '' || (float) $row['score'] <= 0) continue;
        $scoreById[(string) $row['id']] = (float) $row['score'];
    }
    if (!$scoreById) return $map;

    $positionById = rotc_player_position_map($year);
    if (!$positionById) {
        // Fallback if full player DB wasn't reachable.
        $reqs = [];
        foreach (array_chunk(array_keys($scoreById), 250) as $chunk) {
            $reqs[] = ['type' => 'players', 'year' => $year, 'ttl' => 3600, 'params' => ['PLAYERS' => implode(',', $chunk)], 'includeLeague' => false];
        }
        mfl_prefetch($reqs);
        foreach ($reqs as $req) {
            $resp = mfl_cached_get('players', 3600, $req['params'], false);
            foreach (mfl_normalize_list($resp['players']['player'] ?? null) as $p) {
                if (!empty($p['id'])) $positionById[(string) $p['id']] = (string) ($p['position'] ?? '');
            }
        }
    }

    $byPosition = [];
    foreach ($scoreById as $id => $score) {
        $pos = $positionById[$id] ?? '';
        if ($pos === '') continue;
        $byPosition[$pos][$id] = $score;
    }
    foreach ($byPosition as $pos => $scores) {
        arsort($scores);
        $rank = 0;
        $count = count($scores);
        foreach ($scores as $id => $score) {
            $rank++;
            $map[$id] = ['total' => $score, 'rank' => $rank, 'posCount' => $count];
        }
    }
    if ($map) {
        rotc_derived_cache_set($cacheKey, $map);
    }
    return $map;
}

/**
 * MFL collapses single-result lists to a bare associative array instead
 * of a one-item list (confirmed live: TYPE=players with one match
 * returns "player":{...} not "player":[{...}]). Every place that reads
 * a *[] list from the API needs to run it through this first, or a
 * result set of exactly one silently breaks a plain foreach.
 */
/**
 * Set of currently-available (unrostered) player ids in THIS league, via
 * TYPE=freeAgents -> freeAgents.leagueUnit.player[] (same source
 * players/free-agents.php uses). Returned as [playerId => true] so any
 * player-value page can filter its list to "free agents only" with an
 * isset() check. Cached 15 min -- add/drop activity changes it.
 */
/**
 * Current NFL week per MFL (TYPE=nflSchedule with no W returns the current
 * week's schedule and its week number; it rolls over once a week's games
 * finish). Clamped to 1..18; falls back to 1 (preseason/offseason or an
 * MFL failure). Used for "this week" projections and opponents.
 */
function rotc_current_nfl_week(): int {
    static $week = null;
    if ($week !== null) return $week;
    $raw = mfl_cached_get('nflSchedule', 1800, [], false);
    $w = (int) ($raw['nflSchedule']['week'] ?? 0);
    $week = ($w >= 1 && $w <= 18) ? $w : 1;
    return $week;
}

function rotc_free_agent_ids(): array {
    static $ids = null;
    if ($ids !== null) return $ids;
    $raw = mfl_cached_get('freeAgents', 900);
    $ids = [];
    foreach (mfl_normalize_list($raw['freeAgents']['leagueUnit']['player'] ?? null) as $p) {
        if (!empty($p['id'])) $ids[(string) $p['id']] = true;
    }
    return $ids;
}

/**
 * Full-season NFL schedule indexed by week number: [week => matchup[]].
 * Uses MFL's documented TYPE=nflSchedule&W=ALL (1 call instead of 17
 * sequential per-week calls), cached on disk as a derived map. Falls back
 * to parallel per-week fetches if W=ALL returns an unexpected shape.
 */
function rotc_nfl_schedule_all_weeks(int $year, int $ttlSeconds = 1800, int $maxWeek = 18): array {
    static $mem = [];
    $memKey = $year . ':' . $ttlSeconds;
    if (isset($mem[$memKey])) return $mem[$memKey];

    $raw = mfl_cached_get_year('nflSchedule', $year, $ttlSeconds, ['W' => 'ALL'], false);
    $weeks = mfl_normalize_list($raw['fullNflSchedule']['nflSchedule'] ?? $raw['nflSchedule'] ?? null);
    $byWeek = [];
    foreach ($weeks as $wk) {
        if (!is_array($wk) || !isset($wk['week'])) continue;
        $w = (int) $wk['week'];
        if ($w <= 0) continue;
        $byWeek[$w] = mfl_normalize_list($wk['matchup'] ?? null);
    }

    if (!$byWeek) {
        // Fallback: prefetch weeks 1..$maxWeek in parallel.
        $reqs = [];
        for ($w = 1; $w <= $maxWeek; $w++) {
            $reqs[] = ['type' => 'nflSchedule', 'year' => $year, 'ttl' => $ttlSeconds, 'params' => ['W' => $w], 'includeLeague' => false];
        }
        mfl_prefetch($reqs);
        for ($w = 1; $w <= $maxWeek; $w++) {
            $wRaw = mfl_cached_get_year('nflSchedule', $year, $ttlSeconds, ['W' => $w], false);
            $games = mfl_normalize_list($wRaw['nflSchedule']['matchup'] ?? null);
            if ($games) $byWeek[$w] = $games;
        }
    }

    $mem[$memKey] = $byWeek;
    return $byWeek;
}

/**
 * Player ids currently STARTING for a franchise in a given week, read
 * back from a submitted lineup via TYPE=weeklyResults
 * (matchup.franchise.player[].status == "starter"). Returned as
 * [playerId => true] for pre-checking the lineup form; empty array when
 * nothing is submitted yet or the read fails -- callers then fall back to
 * the old "everything unchecked" behavior rather than guessing.
 *
 * NOTE: whether weeklyResults returns a lineup for an UPCOMING week
 * (before kickoff) is not confirmed live -- pages expose a ?debug dump so
 * this can be verified against real submitted lineups.
 */
function rotc_current_starter_ids(string $franchiseId, $week): array {
    if ($franchiseId === '') return [];
    $raw = mfl_cached_get('weeklyResults', 120, ['W' => $week]);
    $out = [];
    foreach (mfl_normalize_list($raw['weeklyResults']['matchup'] ?? null) as $m) {
        foreach (mfl_normalize_list($m['franchise'] ?? null) as $fr) {
            if ((string) ($fr['id'] ?? '') !== $franchiseId) continue;
            foreach (mfl_normalize_list($fr['player'] ?? null) as $p) {
                if (!empty($p['id']) && strtolower((string) ($p['status'] ?? '')) === 'starter') {
                    $out[(string) $p['id']] = true;
                }
            }
        }
    }
    return $out;
}

/**
 * The set of winner ids a franchise has already picked for a given week
 * in the NFL or Fantasy pool, read back via TYPE=pool
 * (poolPicks.franchise[].week[]). Returned as [winnerId => true] so a
 * pick form can pre-select the matching radio (its value is the winner's
 * team code / franchise id). Empty when nothing is submitted or the read
 * fails.
 *
 * The exact per-game shape inside a week row is NOT confirmed live (no
 * picks existed when this league's pool code was first written), so this
 * scans the week row defensively for any pick-like values rather than
 * assuming one layout. Pages expose a ?debug dump to confirm it.
 */
/**
 * TYPE=pool for one pool type, refusing to cache the picks-stripped
 * shape an unauthorised request returns (see mfl_cached_get_year()).
 * Every pool read goes through here so the guard can't be forgotten at
 * one call site.
 */
function rotc_fetch_pool(string $poolType, int $ttlSeconds = 120): ?array {
    return mfl_cached_get('pool', $ttlSeconds, ['POOLTYPE' => $poolType], true, function ($data) {
        foreach (mfl_normalize_list($data['poolPicks']['franchise'] ?? null) as $fr) {
            foreach (mfl_normalize_list($fr['week'] ?? null) as $w) {
                if (!empty($w['game'])) return true;   // real picks present
            }
        }
        // Nobody in the league has picked yet is a legitimate empty, and
        // indistinguishable from the unauthorised shape -- so an empty
        // franchise list is accepted and a populated-but-gameless one is
        // not. That's the only difference the payload actually carries.
        return !mfl_normalize_list($data['poolPicks']['franchise'] ?? null);
    });
}

function rotc_current_pool_pick_ids(string $franchiseId, string $poolType, $week): array {
    if ($franchiseId === '') return [];
    $raw = rotc_fetch_pool($poolType);
    $out = [];
    foreach (mfl_normalize_list($raw['poolPicks']['franchise'] ?? null) as $fr) {
        if ((string) ($fr['id'] ?? '') !== $franchiseId) continue;
        foreach (mfl_normalize_list($fr['week'] ?? null) as $wRow) {
            // Only skip on a week that is present AND different. MFL has
            // been seen omitting the attribute on the week node; treating
            // absent as "not my week" threw away real picks.
            if (isset($wRow['week']) && (int) $wRow['week'] !== (int) $week) continue;
            rotc_collect_pool_pick_values($wRow, $out);
        }
    }
    return $out;
}

/** Recursively harvest 'pick' values from a pool week row (shape-agnostic). */
function rotc_collect_pool_pick_values($node, array &$out): void {
    if (!is_array($node)) return;
    foreach ($node as $k => $v) {
        if ($k === 'pick' && is_scalar($v) && (string) $v !== '') {
            $val = (string) $v;
            $out[$val] = true;
            // An all-digits pick is a FRANCHISE id (the Fantasy pool picks
            // franchises; the NFL pool picks team codes like "SEA", which
            // this leaves alone). MFL is not consistent about zero-padding
            // those to four digits between endpoints, and the caller
            // compares against ids that ARE padded -- so "1" would never
            // match "0001" and the pick would silently render unselected.
            // Storing both spellings makes the lookup immune either way.
            if (ctype_digit($val)) {
                $out[str_pad($val, 4, '0', STR_PAD_LEFT)] = true;
                $out[ltrim($val, '0') !== '' ? ltrim($val, '0') : '0'] = true;
            }
        } elseif (is_array($v)) {
            rotc_collect_pool_pick_values($v, $out);
        }
    }
}

function mfl_normalize_list($val): array {
    if (!is_array($val) || $val === []) return [];
    if (function_exists('array_is_list')) {
        return array_is_list($val) ? $val : [$val];
    }
    $isAssoc = array_keys($val) !== range(0, count($val) - 1);
    return $isAssoc ? [$val] : $val;
}

/**
 * Shared franchise lookup: id => ['name'=>, 'icon'=>, 'abbrev'=>,
 * 'division'=>], keyed by MFL franchise id. Icon is the small helmet
 * graphic (MFL's 'icon' field) — use this over 'logo' (the big banner)
 * for team icons in tables per Matteo's call.
 */
function mfl_franchises(): array {
    static $out = null;
    if ($out !== null) return $out;
    $league = mfl_cached_get('league', 86400);
    $out = [];
    foreach (mfl_normalize_list($league['league']['franchises']['franchise'] ?? null) as $f) {
        $out[$f['id']] = [
            'name'     => trim($f['name']),
            'icon'     => $f['icon'] ?? '',
            'abbrev'   => $f['abbrev'] ?? $f['id'],
            'division' => $f['division'] ?? '',
        ];
    }
    return $out;
}

/**
 * Division id => ['name'=>, 'conference'=>], and conference id => name,
 * from the same league export. Used to group standings the way MFL's
 * own standings report does (conference -> division -> franchises).
 */
function mfl_divisions_conferences(): array {
    static $divisions = null;
    if ($divisions !== null) return $divisions;
    $league = mfl_cached_get('league', 86400);
    $conferences = [];
    foreach (mfl_normalize_list($league['league']['conferences']['conference'] ?? null) as $c) {
        $conferences[$c['id']] = $c['name'];
    }
    $divisions = [];
    foreach (mfl_normalize_list($league['league']['divisions']['division'] ?? null) as $d) {
        $divisions[$d['id']] = [
            'name'           => $d['name'],
            'conference'     => $d['conference'],
            'conferenceName' => $conferences[$d['conference']] ?? $d['conference'],
        ];
    }
    return $divisions;
}

/**
 * How a player currently on a roster was acquired: keeper slot,
 * auction, draft, trade, or a "Waiver/FA" fallback. Originally built
 * for transactions/rosters.php, pulled out here so any other page
 * showing a franchise's roster (franchise/drop-player.php, etc.) can
 * show the same real acquisition history instead of re-deriving it.
 *
 * Looks at current + prior year only (auction/draft/trade all confirmed
 * live to return real per-year data for this league) -- a player from
 * further back than that falls through to the "Waiver/FA" floor, same
 * as MFL's own Rosters page doesn't distinguish waiver from FA either.
 *
 * Returns [$auctionByFranchisePlayer, $draftByFranchisePlayer,
 * $tradeByFranchisePlayer], each keyed "franchiseId|playerId".
 */
function rotc_acquisition_maps(array $franchises): array {
    $curYear = (int) MFL_YEAR;
    $prevYear = $curYear - 1;
    $cacheKey = 'acquisition-maps-' . MFL_LEAGUE_ID . '-' . $curYear;
    $cached = rotc_derived_cache_get($cacheKey, 21600);
    if (is_array($cached) && count($cached) === 3) {
        return $cached;
    }

    // Prefetch all 6 endpoints concurrently instead of 6 sequential roundtrips.
    $years = [$prevYear, $curYear];
    $reqs = [];
    foreach ($years as $y) {
        $ttl = ($y < $curYear) ? 604800 : 21600;
        $reqs[] = ['type' => 'auctionResults', 'year' => $y, 'ttl' => $ttl, 'params' => []];
        $reqs[] = ['type' => 'draftResults',   'year' => $y, 'ttl' => $ttl, 'params' => []];
        $reqs[] = ['type' => 'transactions',   'year' => $y, 'ttl' => $ttl, 'params' => ['TRANS_TYPE' => 'TRADE']];
    }
    mfl_prefetch($reqs);

    $auctionByFranchisePlayer = [];
    $draftByFranchisePlayer = [];
    $tradeByFranchisePlayer = [];

    foreach ($years as $auctionYear) {
        $ttl = ($auctionYear < $curYear) ? 604800 : 21600;
        $auctionRaw = mfl_cached_get_year('auctionResults', $auctionYear, $ttl, []);
        foreach (mfl_normalize_list($auctionRaw['auctionResults']['auctionUnit']['auction'] ?? null) as $a) {
            if (empty($a['franchise']) || empty($a['player'])) continue;
            $key = $a['franchise'] . '|' . $a['player'];
            $bid = $a['winningBid'] ?? '';
            $auctionByFranchisePlayer[$key] = $auctionYear . '|' . $bid;
        }
    }

    foreach ($years as $draftYear) {
        $ttl = ($draftYear < $curYear) ? 604800 : 21600;
        $draftRaw = mfl_cached_get_year('draftResults', $draftYear, $ttl, []);
        foreach (mfl_normalize_list($draftRaw['draftResults']['draftUnit']['draftPick'] ?? null) as $d) {
            $pid = $d['player'] ?? '';
            if (empty($d['franchise']) || $pid === '' || $pid === '0000' || $pid === '----') continue;
            $key = $d['franchise'] . '|' . $pid;
            $draftByFranchisePlayer[$key] = $draftYear . '|' . ($d['round'] ?? '');
        }
    }

    foreach ($years as $tradeYear) {
        $ttl = ($tradeYear < $curYear) ? 604800 : 21600;
        $tradeRaw = mfl_cached_get_year('transactions', $tradeYear, $ttl, ['TRANS_TYPE' => 'TRADE']);
        foreach (mfl_normalize_list($tradeRaw['transactions']['transaction'] ?? null) as $t) {
            if (($t['type'] ?? '') !== 'TRADE') continue;
            $f1 = $t['franchise'] ?? '';
            $f2 = $t['franchise2'] ?? '';
            $f1GaveUp = array_filter(explode(',', $t['franchise1_gave_up'] ?? ''));
            $f2GaveUp = array_filter(explode(',', $t['franchise2_gave_up'] ?? ''));
            foreach ($f1GaveUp as $pid) {
                if ($f2 === '') continue;
                $tradeByFranchisePlayer[$f2 . '|' . $pid] = $tradeYear . '|' . ($franchises[$f1]['abbrev'] ?? $f1);
            }
            foreach ($f2GaveUp as $pid) {
                if ($f1 === '') continue;
                $tradeByFranchisePlayer[$f1 . '|' . $pid] = $tradeYear . '|' . ($franchises[$f2]['abbrev'] ?? $f2);
            }
        }
    }

    $result = [$auctionByFranchisePlayer, $draftByFranchisePlayer, $tradeByFranchisePlayer];
    rotc_derived_cache_set($cacheKey, $result);
    return $result;
}

/**
 * Builds the Acquired column text for one roster row -- keeper slot,
 * or the most recent matching entry from rotc_acquisition_maps(), in
 * that priority order, falling back to "Waiver/FA".
 */
function rotc_acquired_label(string $franchiseId, string $playerId, string $drafted, array $auctionMap, array $draftMap, array $tradeMap): string {
    if ($drafted !== '') return $drafted; // raw keeper slot label, e.g. "K1" -- no reinterpretation
    $key = $franchiseId . '|' . $playerId;
    // Kept deliberately short (2-digit year, franchise ABBREV not full
    // name) -- these tables sit in tight multi-column layouts, and a
    // full franchise name here ("2025 Trade w/ Flaming Chankla
    // Chuckers") was blowing table widths out past their containers.
    if (isset($auctionMap[$key])) {
        [$year, $bid] = explode('|', $auctionMap[$key], 2);
        $yy = substr($year, -2);
        return $bid !== '' ? "'$yy Auction \$$bid" : "'$yy Auction";
    }
    if (isset($draftMap[$key])) {
        [$year, $round] = explode('|', $draftMap[$key], 2);
        $yy = substr($year, -2);
        return $round !== '' ? "'$yy Rd " . (int) $round : "'$yy Draft";
    }
    if (isset($tradeMap[$key])) {
        [$year, $fromAbbrev] = explode('|', $tradeMap[$key], 2);
        $yy = substr($year, -2);
        return "'$yy Trade: $fromAbbrev";
    }
    return 'Waiver/FA';
}

/**
 * All tradable DRAFT PICK assets for every franchise in the league, via
 * TYPE=assets. Player assets in that same response (a bare list of
 * {id}) are ignored here -- rosters()/mfl_franchises() already cover
 * players in the shape callers expect.
 *
 * Lives here (not in franchise/offer-trade.php where it started) so both
 * that page and the /mobile Trade panel can call it -- offer-trade.php
 * isn't a pure library (it renders a page on include), so it can't be
 * required just for this helper.
 *
 * CONFIRMED live via ?debug=assets (2026-07-18): each franchise entry
 * has currentYearDraftPicks.draftPick[] and futureYearDraftPicks.
 * draftPick[]. Each draftPick comes with a ready-to-submit id in its
 * 'pick' field (e.g. "FP_0001_2027_1") and a human-readable
 * 'description'. currentYearDraftPicks was empty for every franchise in
 * the live sample, so its shape is assumed symmetric with
 * futureYearDraftPicks rather than separately confirmed.
 *
 * Returns:
 *   'byFranchise' => [franchiseId => [pickId => label]]
 *   'all' => [pickId => label incl. owning franchise]
 * Requires the caller to have loaded mfl-auth.php (uses the authed call).
 */
function rotc_all_franchise_picks(array $franchises, string $myFranchiseId): array {
    // "Access restricted to league owners" per MFL's docs, so this uses
    // the logged-in owner's session cookie rather than the read-only APIKEY.
    $resp = rotc_mfl_authed_request('export', 'assets');
    $byFranchise = [];
    $all = [];
    if ($resp === null || isset($resp['error'])) return ['byFranchise' => $byFranchise, 'all' => $all];
    foreach (mfl_normalize_list($resp['assets']['franchise'] ?? null) as $f) {
        $fid = (string) ($f['id'] ?? '');
        if ($fid === '') continue;
        $picks = [];
        $draftPicks = array_merge(
            mfl_normalize_list($f['currentYearDraftPicks']['draftPick'] ?? null),
            mfl_normalize_list($f['futureYearDraftPicks']['draftPick'] ?? null)
        );
        foreach ($draftPicks as $p) {
            $id = (string) ($p['pick'] ?? '');
            if ($id === '') continue;
            $label = (string) ($p['description'] ?? $id);
            $picks[$id] = $label;
            $all[$id] = $label . ' (' . ($franchises[$fid]['abbrev'] ?? ($fid === $myFranchiseId ? 'you' : $fid)) . ')';
        }
        $byFranchise[$fid] = $picks;
    }
    return ['byFranchise' => $byFranchise, 'all' => $all];
}
