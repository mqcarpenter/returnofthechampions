-- ============================================================================
-- ROTC League History Database Schema — MFL-direct layer
--
-- Additive to rotchist_schema.sql (does NOT touch/replace those tables).
-- Where rotchist_schema.sql captured mflhistory.com's precomputed leaderboard
-- snapshots, this layer captures the raw, authoritative source data straight
-- from the MyFantasyLeague API: the season-by-season league id chain, each
-- season's franchises, the full game-by-game log (team AND player level),
-- and computed standings.
--
-- Design intent: this is the one atomic fact table (rotchist_mfl_games +
-- rotchist_mfl_player_games) that every "record" style report (most points
-- in a game, career wins, milestones, team pages, player leaderboards) can
-- be derived from via a plain SQL query — no separate leaderboard-refresh
-- step needed. Re-run the ingestion after each week's games and every report
-- built on top of these tables is automatically current.
--
-- Covers seasons 2004 onward (MFL has no record of this league before 2004 —
-- see rotchist_mfl_seasons; 2003 remains covered only by the existing
-- rotchist_standings/rotchist_leaderboard_* tables from mflhistory.com).
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- 1. Season -> MFL league id chain. This league used a DIFFERENT MFL league
--    id every year from 2004-2016, then settled on one stable id from 2017
--    onward. Discovered from TYPE=league's own "history" block, not
--    hardcoded, so it self-updates as new seasons are added.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rotchist_mfl_seasons (
    season          SMALLINT UNSIGNED NOT NULL,
    mfl_league_id   VARCHAR(20) NOT NULL,
    mfl_host        VARCHAR(60) NULL,   -- e.g. www42.myfantasyleague.com, as reported for that season
    PRIMARY KEY (season)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 2. Per-season MFL franchises. MFL's own franchise ids (e.g. "0005") are
--    scoped to that season's league id and are NOT guaranteed to refer to
--    the same real-world team across different years/league-id eras. Each
--    row here is resolved, by team name, against the existing
--    rotchist_team_names history table so franchise_id ties back to one
--    stable identity in rotchist_franchises across all 23 seasons.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rotchist_mfl_franchises (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    season           SMALLINT UNSIGNED NOT NULL,
    mfl_franchise_id VARCHAR(10) NOT NULL,   -- e.g. "0005", as used by MFL that season
    franchise_name   VARCHAR(100) NOT NULL,
    division         VARCHAR(100) NULL,
    conference       VARCHAR(100) NULL,
    franchise_id     INT UNSIGNED NULL,      -- resolved link to rotchist_franchises.id, NULL if no confident name match
    PRIMARY KEY (id),
    UNIQUE KEY uq_season_mflid (season, mfl_franchise_id),
    KEY idx_franchise (franchise_id),
    KEY idx_season (season)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 3. The atomic game log — every regular-season and postseason matchup,
--    both teams, both final scores. Everything else (records, streaks,
--    milestones, career totals) is derivable from this table with a query.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rotchist_mfl_games (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    season                SMALLINT UNSIGNED NOT NULL,
    week                  TINYINT UNSIGNED NOT NULL,
    is_playoff            TINYINT(1) NOT NULL DEFAULT 0,
    franchise1_mfl_id     VARCHAR(10) NOT NULL,
    franchise1_id         INT UNSIGNED NULL,   -- resolved rotchist_franchises.id
    franchise1_score      DECIMAL(7,2) NULL,
    franchise1_is_home    TINYINT(1) NULL,
    franchise1_result     ENUM('W','L','T') NULL,
    franchise2_mfl_id     VARCHAR(10) NOT NULL,
    franchise2_id         INT UNSIGNED NULL,
    franchise2_score      DECIMAL(7,2) NULL,
    franchise2_result     ENUM('W','L','T') NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_season_week_matchup (season, week, franchise1_mfl_id, franchise2_mfl_id),
    KEY idx_season (season),
    KEY idx_franchise1 (franchise1_id),
    KEY idx_franchise2 (franchise2_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 4. One-time(ish) player id -> name/position/team lookup, refreshed
--    periodically since players change teams. MFL's player ids are stable
--    over time, so this is shared across all seasons rather than per-season.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rotchist_mfl_players (
    id          VARCHAR(10) NOT NULL,   -- MFL player id, e.g. "13116"
    name        VARCHAR(100) NOT NULL,  -- "Last, First" as MFL formats it
    position    VARCHAR(10) NULL,
    nfl_team    VARCHAR(5) NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 5. Player-level score for every game — this is what makes "top player
--    score in a game", career/season player leaderboards, etc. possible.
--    One row per player per matchup they were on a roster for (starter or
--    bench); game_id ties back to the team-level matchup in
--    rotchist_mfl_games.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rotchist_mfl_player_games (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    game_id           INT UNSIGNED NOT NULL,
    season            SMALLINT UNSIGNED NOT NULL,
    week              TINYINT UNSIGNED NOT NULL,
    is_playoff         TINYINT(1) NOT NULL DEFAULT 0,
    franchise_mfl_id  VARCHAR(10) NOT NULL,
    franchise_id      INT UNSIGNED NULL,
    player_id         VARCHAR(10) NOT NULL,
    status            ENUM('starter','nonstarter') NOT NULL,
    should_start      TINYINT(1) NULL,
    score             DECIMAL(6,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_game_franchise_player (game_id, franchise_mfl_id, player_id),
    KEY idx_season (season),
    KEY idx_player (player_id),
    KEY idx_franchise (franchise_id),
    CONSTRAINT fk_playergames_game FOREIGN KEY (game_id) REFERENCES rotchist_mfl_games (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 6. Standings, computed from rotchist_mfl_games (regular season only) at
--    ingest time — not trusted blindly from MFL's own leagueStandings
--    export, whose abbreviated field names (pwr, dp, h2hwlt, etc.) aren't
--    all self-evident. Division/conference come from rotchist_mfl_franchises.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS rotchist_mfl_standings (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    season          SMALLINT UNSIGNED NOT NULL,
    franchise_mfl_id VARCHAR(10) NOT NULL,
    franchise_id    INT UNSIGNED NULL,
    division        VARCHAR(100) NULL,
    conference      VARCHAR(100) NULL,
    wins            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    losses          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    ties            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    pf              DECIMAL(8,2) NOT NULL DEFAULT 0,
    pa              DECIMAL(8,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_season_franchise (season, franchise_mfl_id),
    KEY idx_season (season),
    KEY idx_franchise (franchise_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- Example queries — this is the payoff: every mflhistory.com-style report is
-- just a query away once the tables above are loaded.
-- ============================================================================

-- Most points scored in a single game (team level), all-time:
--   SELECT season, week, franchise1_score AS score, franchise1_id FROM rotchist_mfl_games
--   UNION ALL
--   SELECT season, week, franchise2_score, franchise2_id FROM rotchist_mfl_games
--   ORDER BY score DESC LIMIT 15;

-- Career wins by franchise:
--   SELECT franchise_id, SUM(w) wins FROM (
--     SELECT franchise1_id AS franchise_id, (franchise1_result='W') AS w FROM rotchist_mfl_games WHERE NOT is_playoff
--     UNION ALL
--     SELECT franchise2_id, (franchise2_result='W') FROM rotchist_mfl_games WHERE NOT is_playoff
--   ) x GROUP BY franchise_id ORDER BY wins DESC;

-- Top individual player scores in a single game, ever:
--   SELECT pg.season, pg.week, p.name, p.position, pg.score, pg.franchise_id
--   FROM rotchist_mfl_player_games pg JOIN rotchist_mfl_players p ON p.id = pg.player_id
--   WHERE pg.status = 'starter'
--   ORDER BY pg.score DESC LIMIT 50;
