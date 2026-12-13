#!/bin/sh
# tools/weekly_history_update.sh
#
# Weekly refresh of everything under Reports -> Historical Stats, run by cron
# on the host:
#   1. Game log, standings and player scores for the current season's
#      completed weeks (rotchist_mfl_ingest.php). Records, the current-season
#      crown, head to head, rivalries and this week's matchups follow from it.
#   2. The Trade Tracker: the commissioner-only Trade Offers report for the
#      current season (trade_offers_backfill.py --season, then
#      trade_offers_ingest.php). Needs the commissioner cookie in
#      ~/.mfl_commish_cookie (chmod 600); skipped with a note if it's missing.
#
# Scratch files go to $ROTC_DATA_DIR (default ~/rotc_data), OUTSIDE the git
# checkout, so a run never leaves changes that would block `git pull`.
#
# cPanel cron (Tuesday and Friday 9am server time; Friday catches MFL stat corrections):
#   0 9 * * 2,5 /bin/sh $HOME/<path-to-site>/manage/tools/weekly_history_update.sh >> $HOME/rotc_data/weekly.log 2>&1

cd "$(dirname "$0")/.." || exit 1          # -> manage/
DATA="${ROTC_DATA_DIR:-$HOME/rotc_data}"
mkdir -p "$DATA" && chmod 700 "$DATA"
echo "=== $(date '+%Y-%m-%d %H:%M') weekly history update"

# config.php lives beside the docroot on the host (two levels above manage/).
if [ -z "${ROTC_CONFIG_PATH:-}" ]; then
  for c in ../../config.php ../config.php config.php; do
    [ -f "$c" ] && { ROTC_CONFIG_PATH="$(cd "$(dirname "$c")" && pwd)/config.php"; break; }
  done
fi
[ -n "${ROTC_CONFIG_PATH:-}" ] || { echo "cannot find config.php (set ROTC_CONFIG_PATH)"; exit 1; }
export ROTC_CONFIG_PATH
YEAR=$(php -r 'require getenv("ROTC_CONFIG_PATH"); echo (int) MFL_YEAR;')
case "$YEAR" in
  [0-9][0-9][0-9][0-9]) ;;
  *) echo "could not read MFL_YEAR from config.php"; exit 1 ;;
esac
status=0

php tools/rotchist_mfl_ingest.php --quiet || status=1

if [ -n "${MFL_COMMISH_COOKIE:-}" ] || [ -s "$HOME/.mfl_commish_cookie" ]; then
  if python3 -B tools/trade_offers_backfill.py --season "$YEAR" \
       --out "$DATA/trade_offers.json" --cache "$DATA/cache" > "$DATA/trade_scrape.log" 2>&1; then
    tail -n 1 "$DATA/trade_scrape.log"
    php tools/trade_offers_ingest.php --json="$DATA/trade_offers.json" > "$DATA/trade_ingest.log" 2>&1 \
      && tail -n 2 "$DATA/trade_ingest.log" \
      || { echo "trade ingest FAILED (see $DATA/trade_ingest.log)"; status=1; }
  else
    echo "trade scrape FAILED (see $DATA/trade_scrape.log; an expired MFL login shows as 'session is logged out')"
    status=1
  fi
else
  echo "trade offers skipped: no ~/.mfl_commish_cookie"
fi

exit $status
