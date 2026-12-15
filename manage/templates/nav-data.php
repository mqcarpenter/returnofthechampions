<?php
/**
 * templates/nav-data.php
 * Pure PHP: login/session state, $base path resolution, $nav_items
 * (the mega-menu structure), $tabs, and the rotc_nav_sub_item() render
 * helper. No HTML output at all -- split out of header.php so
 * templates/nav.php (the actual <nav> markup) can be shared between
 * this app's own header.php AND the WordPress theme's header.php,
 * without WordPress needing header.php's own <!DOCTYPE>/<head>/<body>
 * (which would collide with wp_head() and every plugin that hooks it
 * for its own CSS/JS -- wpForo and Echo Knowledge Base both do).
 *
 * $current_tab (string) - which second-row tab is active, e.g. 'main'
 * $is_logged_in (bool)  - controls LOGIN vs LOGOUT label
 *
 * Safe to require_once from anywhere on this filesystem (this app or
 * the WordPress theme) -- $base is computed from where THIS file
 * physically lives on disk, never from the calling script's own path
 * or SCRIPT_NAME, so it resolves correctly regardless of caller.
 */
$current_tab = $current_tab ?? 'main';


// Real login state, not a placeholder -- see includes/mfl-auth.php.
// Loading this here (before any HTML output) rather than requiring
// every calling page to do it means Login/Logout always reflects
// reality even on pages that don't otherwise touch auth at all.
$rotc_ownerUsername = null;
$rotc_ownerHelmetUrl = null;
$rotc_configPath = getenv('ROTC_CONFIG_PATH') ?: (dirname($_SERVER['DOCUMENT_ROOT']) . '/config.php');
if (file_exists($rotc_configPath)) {
    require_once $rotc_configPath;
    require_once __DIR__ . '/../includes/mfl-api.php';
    require_once __DIR__ . '/../includes/mfl-auth.php';
    require_once __DIR__ . '/../includes/helmets.php';
    // Only open a PHP session when the visitor already has a session cookie
    // (or a caller like login.php/rotc_require_login() already opened one).
    // Skipping session_start() for anonymous visitors avoids disk I/O,
    // session lock contention, and no-cache headers on public/WP pages.
    $rotc_hadSession = (session_status() === PHP_SESSION_ACTIVE);
    $rotc_hasSession = rotc_session_start_if_exists();
    if (!isset($is_logged_in)) {
        $is_logged_in = $rotc_hasSession && rotc_mfl_logged_in();
    }
    if ($is_logged_in) {
        $rotc_ownerUsername = rotc_mfl_username();
        $rotc_ownerFranchiseId = rotc_mfl_franchise_id() ?? rotc_mfl_resolve_franchise_id();
        if ($rotc_ownerFranchiseId) {
            $rotc_ownerHelmetUrl = rotc_helmet_src($rotc_ownerFranchiseId);
        }
        // Ensure CSRF token is persisted before releasing the session lock
        // so downstream GET forms can read $_SESSION['rotc_csrf'] lock-free.
        if (session_status() === PHP_SESSION_ACTIVE && empty($_SESSION['rotc_csrf'])) {
            $_SESSION['rotc_csrf'] = bin2hex(random_bytes(32));
        }
    }
    // Release the exclusive PHP session file lock on GET requests before
    // downstream MFL/WP fetches run, so concurrent AJAX calls (ticker,
    // live-wire, other tabs) never queue behind a slow page load.
    if (session_status() === PHP_SESSION_ACTIVE && !$rotc_hadSession && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        session_write_close();
    }
}
$is_logged_in = $is_logged_in ?? false;

// Site-root base path, computed from where THIS file (templates/header.php)
// physically lives on disk, not from the currently-executing script's own
// path. That distinction matters now that pages are foldered by nav
// section (scores/, transactions/, players/, draft-auction/, league/,
// franchise/) -- dirname(SCRIPT_NAME) would give a different (wrong)
// answer for every page depending which subfolder it sits in, breaking
// the CSS link, the nav logo, and every nav href. templates/ never moves
// relative to the site root, so walking up one level from __DIR__ always
// finds the real root regardless of how deep the calling page is.
$siteRootFs = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/');
$docRoot    = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
$base = ($docRoot !== '' && strpos($siteRootFs, $docRoot) === 0)
    ? substr($siteRootFs, strlen($docRoot))
    : '';
if ($base === '.') $base = '';

// SEASON ROLLOVER: same reminder as the original rotc-header.html —
// find-and-replace the /2026/ path segment in these URLs once a year.
$mfl = 'https://www42.myfantasyleague.com/2026';
// Pages are foldered by which nav section they belong to (scores/,
// transactions/, players/, draft-auction/, league/, franchise/) instead
// of all sitting flat in the site root -- purely an organizational
// change, matches this menu 1:1. Update BOTH the folder a page lives in
// and its href here together, or a link goes stale.
// Franchise sub-item rows are [label, url, inactive]. 'inactive' (bool)
// renders the item in a shadowy/disabled style (see .rotc-nav-inactive
// in mfl26.css) while still listing it -- used for "Make a Draft Pick"
// and "Open an Auction", neither of which is a live/active element
// right now (no draft or auction currently running).
//
// Every Franchise action below that points at a local franchise/*.php
// page is a REAL write action against MFL (submits/drops/trades/picks
// actually go through), gated behind login.php -- see
// includes/mfl-auth.php. "Make a Draft Pick" and "Open an Auction"
// still point at MFL directly: confirmed live against MFL's own Import
// API reference (api_info?STATE=details&CCAT=import) that live
// draft-pick and live-auction-bid actions are NOT part of the
// documented import API at all (only bulk post-hoc draftResults /
// auctionResults imports exist, meant for loading an already-completed
// offline draft, not live picks) -- those only happen through MFL's
// own live draft/auction room, so there's no real write action to
// build here even though the site now has real login.
//
// STATUS (2026-09-01): the snake draft is done and the league has moved
// to the live AUCTION, so the two rows swapped states. "Make a Draft
// Pick" is now INACTIVE -- greyed out AND non-clickable (see
// rotc_nav_sub_item() below, which renders an inactive row as a <span>,
// not a dead <a>). "Make an Auction Bid" is ACTIVE and points at this
// site's own page, draft-auction/auction-bid.php, which reproduces
// MFL's O=43 flow (find a free agent, put them up for auction) against
// the owner's own MFL session.

// Small inline WhatsApp glyph for the Community dropdown's "WhatsApp
// Group" row -- same path data as the standalone icon this replaces,
// just sized for sitting next to text (16px) rather than standing
// alone in the bar (22px).
const ROTC_NAV_WHATSAPP_ICON = '<svg viewBox="0 0 32 32" width="16" height="16" fill="currentColor" aria-hidden="true" style="margin-right:6px;vertical-align:-3px;"><path d="M16.004 3C9.376 3 4 8.373 4 15c0 2.315.646 4.478 1.768 6.32L4 29l7.86-1.717A11.94 11.94 0 0 0 16.004 27C22.63 27 28 21.627 28 15S22.63 3 16.004 3zm6.99 16.845c-.297.836-1.47 1.53-2.412 1.73-.642.135-1.48.243-4.302-.924-3.61-1.494-5.933-5.156-6.115-5.394-.176-.238-1.464-1.95-1.464-3.72s.914-2.64 1.24-3.003c.297-.33.652-.412.87-.412.218 0 .436.002.626.011.2.01.47-.076.735.561.297.703.965 2.34 1.05 2.51.088.17.147.37.03.6-.117.23-.176.373-.35.574-.176.202-.37.45-.53.605-.176.17-.36.354-.155.694.206.34.916 1.51 1.966 2.446 1.35 1.204 2.49 1.577 2.83 1.755.34.176.54.147.74-.089.2-.235.85-.99 1.078-1.33.23-.34.46-.283.77-.17.31.117 1.98.933 2.32 1.102.34.17.564.253.647.394.083.14.083.813-.214 1.65z"/></svg>';

$nav_items = [
  // Every top-level item is a mega menu now (see rotc_nav_mega() below),
  // per Matteo's request after the Records redesign: grouped columns,
  // one-line descriptions, a "Jump to" row of tiles for the most-used
  // pages. Row shape: [label, href, description?, tileBadge?], plus
  // optional keys 'inactive' => true (greyed, unclickable <span>, same
  // reasoning as rotc_nav_sub_item()) and 'icon' => trusted SVG literal.
  'Scores' => ['wide' => true, 'mega' => ['groups' => [
    ['title' => 'Jump to', 'feature' => true, 'rows' => [
      ['Live Scoring', "$base/scores/live-scoring", 'Every game, updating live', 'LIVE'],
      ['Standings', "$base/scores/standings", 'Records, divisions & pools', 'STD'],
      ['Playoff Brackets', "$base/scores/playoff-brackets", 'The road to the title', '🏆'],
    ]],
    ['title' => 'This Week', 'rows' => [
      ['Starting Lineups', "$base/scores/starting-lineups", 'Who everyone is playing'],
      ['Fantasy Schedule', "$base/scores/fantasy-schedule"],
      ['Top 10 Games', "$base/scores/top-games", 'The matchups to watch'],
      ['Fantasy Previews', "$mfl/options?L=67102&O=207"],
      ['NFL Schedule', "$base/scores/nfl-schedule"],
    ]],
    ['title' => 'Results & Rankings', 'rows' => [
      ['Weekly Results', "$base/scores/weekly-results", 'Every final score'],
      ['Weekly Summary', "$base/scores/weekly-summary"],
      ['Fantasy Recaps', "$base/scores/weekly-recap-article", 'The week in writing'],
      ['Power Rank', "$base/scores/power-rank", 'Who is really the best'],
    ]],
  ]]],
  // Franchise: every local franchise/*.php page is a REAL write action
  // against MFL, gated behind login.php (includes/mfl-auth.php). "Make a
  // Draft Pick" stays listed but inactive: the draft is over, and live
  // draft picks are not part of MFL's import API anyway (only its own
  // draft room does them), so there is no local page to build.
  'Franchise' => ['wide' => true, 'mega' => ['groups' => [
    ['title' => 'Jump to', 'feature' => true, 'rows' => [
      ['Submit Lineup', "$base/franchise/submit-lineup.php", 'Set this week\'s starters', 'LINE'],
      ['Offer a Trade', "$base/franchise/offer-trade.php", 'Build and send a deal', 'TRD'],
      ['Drop a Player', "$base/franchise/drop-player.php", 'Free up a roster spot', 'DROP'],
    ]],
    ['title' => 'Roster Moves', 'rows' => [
      ['Trade Bait', "$base/franchise/trade-bait", 'Who is on the block'],
      ['Make an Auction Bid', "$base/draft-auction/auction-bid", 'Put a free agent up for auction'],
      ['Make a Draft Pick', "$mfl/options?L=67102&O=52", 'Draft is over', 'inactive' => true],
    ]],
    ['title' => 'Weekly Picks', 'rows' => [
      ['NFL Pool Pick', "$base/franchise/pool-pick.php", 'Pick the NFL games'],
      ['ROTC Pick \'Em', "$base/franchise/rotc-pickem.php", 'Pick the league matchups'],
      ['Survivor Pick', "$base/franchise/survivor-pick.php", 'One team a week, no repeats'],
    ]],
  ]]],
  'Players' => ['wide' => true, 'mega' => ['groups' => [
    ['title' => 'Jump to', 'feature' => true, 'rows' => [
      ['Top Performers', "$base/players/top-performers", 'Player stats & leaders', 'TOP'],
      ['Free Agents', "$base/players/free-agents", 'Everyone available', 'FA'],
      ['Injury Report', "$base/players/injury-report", 'Who is hurt this week', 'INJ'],
    ]],
    ['title' => 'Start / Sit', 'rows' => [
      ['Who Should I Start?', "$base/players/who-should-i-start", 'Head-to-head lineup help'],
      ['Projected Stats', "$base/players/projected-stats"],
      ['Points Allowed by Position', "$base/players/points-allowed", 'Matchup strength'],
    ]],
    ['title' => 'Trends & News', 'rows' => [
      ['Top Adds / Drops / Starters', "$base/players/top-adds-drops-starters", 'What other leagues are doing'],
      ['Player News', "$mfl/news_articles?L=67102&P=*"],
    ]],
  ]]],
  // Select Keepers, Keepers, All Reports and the AAV Report stay unlinked
  // (pages still exist): AAV is other leagues' average price on a $1,000
  // budget, which means nothing in this IDP keeper league on $500.
  'Draft & Auction' => ['wide' => false, 'mega' => ['groups' => [
    ['title' => 'Draft', 'rows' => [
      ['Live Draft Board', "$base/draft-board", 'Follow the draft as it happens'],
      ['Draft Results', "$base/draft-auction/draft-results"],
      ['ADP Report', "$base/draft-auction/adp-report", 'Average draft position'],
    ]],
    ['title' => 'Auction', 'rows' => [
      ['Auction Bid', "$base/draft-auction/auction-bid", 'Nominate or bid'],
      ['Auction Results', "$base/draft-auction/auction-results"],
    ]],
  ]]],
  // League Champions and Franchise Setup (both MFL links) removed per
  // Matteo's request; Hall of Fame under Records covers champions.
  'League' => ['wide' => false, 'mega' => ['groups' => [
    ['title' => 'The League', 'rows' => [
      ['League Calendar', "$base/league/league-calendar", 'Key dates & deadlines'],
      ['League Rules', "$base/league/league-rules"],
      ['Franchise Information', "$base/league/franchise-information", 'Owners & teams'],
    ]],
  ]]],
  // Formerly "Transactions", then "Reports", now "Records" (below).
  // Sits in Franchise's old spot in the menu order per Matteo's request.
  // NFL Pool / Pick 'Em / Survivor results moved here from League;
  // Accounting and Franchise Summary were dropped altogether (explicit
  // removal request); Add/Drops folded into Franchise -> Drop a Player;
  // Taxi Squad and My Links dropped altogether too.
  // Records: formerly "Reports". Rebuilt as a real mega menu (grouped
  // columns, short descriptions, three "Jump to" tiles and a player search
  // bar) per Matteo's request, so the key history data -- head to head,
  // player records -- is one click away instead of buried behind the
  // general Historical Stats link. Rendered by nav.php's 'mega' branch;
  // the #hist-* hashes open that tab on history/index.php (which also
  // listens for hashchange, for clicks made while already on that page).
  // Row shape: [label, href, description?, tileBadge?]. Tiles live only in
  // the 'feature' group.
  'Records' => ['wide' => true, 'mega' => [
    'groups' => [
      ['title' => 'Jump to', 'feature' => true, 'rows' => [
        ['Head to Head', "$base/history/#hist-h2h", 'Any two teams, all-time series', 'H2H'],
        ['Player Records', "$base/history/#hist-players", 'Profiles, careers & best games by position', 'PLY'],
        // Hall of Fame: every confirmed champion 2017-present, from MFL's
        // own playoff-bracket API (includes/hall-of-fame.php).
        ['Hall of Fame', "$base/history/hall-of-fame", 'Every champion since 2017', '🏆'],
      ]],
      ['title' => 'Record Book', 'rows' => [
        ['Single Game', "$base/history/#hist-single-game", 'Biggest scores & blowouts'],
        ['Single Season', "$base/history/#hist-single-season", 'Best & worst seasons'],
        ['Career', "$base/history/#hist-career", 'All-time franchise totals'],
        ['Postseason', "$base/history/#hist-postseason", 'Playoff records'],
        ['Milestones', "$base/history/#hist-milestones"],
      ]],
      ['title' => 'Trades & Moves', 'rows' => [
        ['Trades', "$base/transactions/trades", 'Every deal this season'],
        ['Trade Market', "$base/history/#hist-trade-market", 'All-time trade history'],
        ['Transactions', "$base/transactions/transactions"],
        ['Rosters', "$base/transactions/rosters"],
      ]],
      ['title' => 'Pools', 'rows' => [
        ['NFL Pool', "$base/scores/standings#nfl-pool"],
        ["ROTC Pick 'Em", "$base/scores/standings#fantasy-pool"],
        ['Survivor', "$base/scores/standings#survivor-pool"],
      ]],
    ],
    // Player search: plain GET to the history page's own lookup (?pq=),
    // so no DB work happens in the nav itself (it renders on every page,
    // WordPress included).
    'search' => [
      'label' => 'Find a player',
      'action' => "$base/history/",
      'param' => 'pq',
      'hash' => 'hist-players',
      'placeholder' => 'e.g. Josh Allen, Demaryius Thomas',
      'more' => ['Full Historical Stats', "$base/history/"],
    ],
  ]],
  // Community: WhatsApp group, Smack Board (wpForo) and FAQ (Echo KB).
  // The last two live on the WordPress side, so their paths are root-
  // relative, not $base-prefixed. WhatsApp keeps its own icon as its tile.
  'Community' => ['wide' => false, 'mega' => ['groups' => [
    ['title' => 'Community', 'feature' => true, 'rows' => [
      ['WhatsApp Group', 'https://chat.whatsapp.com/HaQkAJiqi90IEmhnoqhlBr', 'League chat', '', 'icon' => ROTC_NAV_WHATSAPP_ICON],
      ['Smack Board', '/community/', 'Talk trash, in writing', '💬'],
      ['FAQ', '/faq/', 'How the league works', '?'],
    ]],
  ]]],
];

// Label + href per tab -- href defaults to "$base/$slug" (unchanged
// behavior for main/auction/gameday, neither of which have a real page
// yet), except 'standings' which now needs the scores/ subfolder since
// standings.php moved there with the rest of the Scores-section pages.
// 'season-deets' and 'auction' removed per Matteo's request -- unneeded,
// neither ever had a real page behind it (no auction.php exists).
/**
 * One rendered submenu row. $row is [label, href, inactiveFlag?, iconSvgHtml?].
 *
 * An inactive row is a <span>, not an <a> -- greying out a live link
 * still leaves it clickable (and still lets a screen reader announce it
 * as a link), which is exactly the trap "Make a Draft Pick" was in once
 * the draft ended: it looked disabled but would happily send an owner to
 * MFL's pick page for a draft that is over. aria-disabled says the same
 * thing to assistive tech that the muted styling says visually.
 *
 * MFL's own domain specifically opens in a popup window so the owner
 * keeps this site behind them -- that's about MFL holding the clock,
 * not "any absolute URL". Confirmed this was over-broad the moment
 * WhatsApp/FAQ/Smack Board (the Community dropdown) needed a plain
 * external/same-site link instead: the old `preg_match('~^https?://~')`
 * check would have popup-windowed those too.
 *
 * $iconSvgHtml (optional) is raw, trusted markup (never user input --
 * only ever a hardcoded SVG literal from $nav_items below), prepended
 * inside the link/span for rows like WhatsApp that want a recognizable
 * icon next to their label.
 */
function rotc_nav_sub_item(array $row): string {
    $label = htmlspecialchars((string) $row[0]);
    $icon = $row[3] ?? '';
    if (!empty($row[2])) {
        return '<span class="rotc-nav-inactive" aria-disabled="true">' . $icon . $label . '</span>';
    }
    $href = htmlspecialchars((string) $row[1]);
    $attrs = '';
    if (preg_match('~^https?://([^/]*\.)?myfantasyleague\.com~i', (string) $row[1])) {
        $attrs = ' target="_blank" rel="noopener"'
               . ' onclick="window.open(this.href,\'rotc_mfl\','
               . '\'width=1200,height=900,resizable=yes,scrollbars=yes\'); return false;"';
    } elseif (preg_match('~^https?://~i', (string) $row[1])) {
        // A genuine external link that isn't MFL (WhatsApp) -- a normal
        // new tab, not a popup.
        $attrs = ' target="_blank" rel="noopener"';
    }
    return '<a href="' . $href . '"' . $attrs . ' class="rotc-nav-sub-link">' . $icon . $label . '</a>';
}

/**
 * A mega-menu panel ($nav_items[...]['mega']): grouped columns of links with
 * optional one-line descriptions, a 'feature' group drawn as tiles, and an
 * optional search bar. Rows are [label, href, description?, tileBadge?];
 * every value is a hardcoded literal from $nav_items, but all of it is still
 * escaped. Links go through the same MFL-popup / external-tab rules as
 * rotc_nav_sub_item() via rotc_nav_link_attrs().
 */
function rotc_nav_link_attrs(string $href): string {
    if (preg_match('~^https?://([^/]*\.)?myfantasyleague\.com~i', $href)) {
        return ' target="_blank" rel="noopener"'
             . ' onclick="window.open(this.href,\'rotc_mfl\','
             . '\'width=1200,height=900,resizable=yes,scrollbars=yes\'); return false;"';
    }
    return preg_match('~^https?://~i', $href) ? ' target="_blank" rel="noopener"' : '';
}

function rotc_nav_mega(array $mega, string $idPrefix): string {
    $h = fn($s) => htmlspecialchars((string) $s);
    $groups = $mega['groups'];
    // Column count drives the desktop grid; narrow menus (one or two
    // groups) hang under their own item instead of spanning the bar.
    $style = '--rotc-mega-cols:' . count($groups) . ';--rotc-mega-w:' . min(1040, 270 * count($groups) + 60) . 'px';
    $out = '<div class="rotc-mega" style="' . $style . '"><div class="rotc-mega-inner"><div class="rotc-mega-grid">';
    foreach ($groups as $g) {
        $feature = !empty($g['feature']);
        $out .= '<div class="rotc-mega-group' . ($feature ? ' rotc-mega-feature' : '') . '">'
              . '<div class="rotc-mega-title">' . $h($g['title']) . '</div><ul>';
        foreach ($g['rows'] as $r) {
            $href = (string) $r[1];
            $desc = isset($r[2]) && $r[2] !== '' ? '<small>' . $h($r[2]) . '</small>' : '';
            // 'icon' is a trusted SVG literal from $nav_items (never input).
            $badge = !empty($r['icon']) ? $r['icon'] : (isset($r[3]) && $r[3] !== '' ? $h($r[3]) : '');
            $inner = $feature && $badge !== ''
                ? '<span class="rotc-mega-ico" aria-hidden="true">' . $badge . '</span><span>' . $h($r[0]) . $desc . '</span>'
                : '<span>' . $h($r[0]) . $desc . '</span>';
            if (!empty($r['inactive'])) {
                $out .= '<li><span class="rotc-mega-link rotc-nav-inactive" aria-disabled="true">' . $inner . '</span></li>';
            } else {
                $out .= '<li><a class="rotc-mega-link rotc-nav-sub-link" href="' . $h($href) . '"' . rotc_nav_link_attrs($href) . '>' . $inner . '</a></li>';
            }
        }
        $out .= '</ul></div>';
    }
    $out .= '</div>';
    if (!empty($mega['search'])) {
        $s = $mega['search'];
        $id = $idPrefix . '-q';
        // The #hash in the action keeps the results on the right tab.
        $action = $s['action'] . (!empty($s['hash']) ? '#' . $s['hash'] : '');
        $out .= '<form class="rotc-mega-search" method="get" action="' . $h($action) . '" role="search">'
              . '<label for="' . $h($id) . '">' . $h($s['label']) . '</label>'
              . '<input id="' . $h($id) . '" type="search" name="' . $h($s['param']) . '" placeholder="' . $h($s['placeholder']) . '" required>'
              . '<button type="submit">Search</button>';
        if (!empty($s['more'])) {
            $out .= '<a class="rotc-mega-more" href="' . $h($s['more'][1]) . '">' . $h($s['more'][0]) . ' &rarr;</a>';
        }
        $out .= '</form>';
    }
    return $out . '</div></div>';
}

$tabs = [
  'main'          => ['label' => 'Main',         'href' => $base !== '' ? $base . '/' : '/'],
  'gameday'       => ['label' => 'Gameday',       'href' => "$base/gameday"],
  'standings'     => ['label' => 'Standings',     'href' => "$base/scores/standings"],
  'top-games'     => ['label' => 'Top Ten Games to Watch', 'href' => "$base/scores/top-games"],
];
