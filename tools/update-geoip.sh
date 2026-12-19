#!/usr/bin/env bash
# Refreshes the bundled GeoIP databases (src/library/ClientFence/GeoIP/Databases) from sapics
# ip-location-db (PDDL country "user-country", PDDL ASN "iptoasn-asn", a new build every day),
# so a release ships a current copy. Installs update them every 7 days (System cron, GeoIP\Reader).
#
#   tools/update-geoip.sh               download both, check them, put them in place
#   tools/update-geoip.sh --check DAYS  check usability and age, accepting older files identical to upstream's latest
#
# Both use GeoIP\Reader::checkDatabase(), the check installs run on their weekly download, in the
# test image (built from this checkout). Commit the new files with the release.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
DB="$ROOT/src/library/ClientFence/GeoIP/Databases"
BASE=https://github.com/sapics/ip-location-db/releases/download/latest
MAX_DAYS=""
case ${1:-} in
  "") ;;
  --check) [[ ${2:-} =~ ^[0-9]+$ ]] || { echo "--check needs a number of days" >&2; exit 2; }; MAX_DAYS=$2 ;;
  *) sed -n '6,7p' "$0" | sed 's/^# //'; exit 2 ;;
esac

docker build -q --target test -t clientfence-test "$ROOT" >/dev/null

# Reports build dates and stale kinds, and fails when a database is not usable.
check() {
  docker run --rm --memory=3g --cpus=2 -v "$1:/db:ro" -e MAX_DAYS="$MAX_DAYS" clientfence-test php -r '
    require "src/vendor/autoload.php";
    $failed = false;
    foreach (["country" => "/db/CC0-Country.mmdb", "asn" => "/db/PDDL-ASN.mmdb"] as $kind => $file) {
        try {
            ClientFence\GeoIP\Reader::checkDatabase($file, $kind);
            $built = (new MaxMind\Db\Reader($file))->metadata()->buildEpoch;
            $days = intdiv(time() - $built, 86400);
            echo "$kind database: built ", gmdate("Y-m-d", $built), " ($days days ago)\n";
            if (getenv("MAX_DAYS") !== "" && $days > (int) getenv("MAX_DAYS")) {
                echo "stale $kind\n";
            }
        } catch (Throwable $e) {
            echo "$kind database: not usable: ", $e->getMessage(), "\n";
            $failed = true;
        }
    }
    exit($failed ? 1 : 0);'
}

if [[ -n $MAX_DAYS ]]; then
  failed=0
  report=$(check "$DB") || failed=$?
  while IFS= read -r line; do
    case $line in
      'stale country') file=CC0-Country.mmdb; upstream=user-country.mmdb ;;
      'stale asn') file=PDDL-ASN.mmdb; upstream=iptoasn-asn.mmdb ;;
      *) printf '%s\n' "$line"; continue ;;
    esac
    if (
      work=$(mktemp -d) || exit
      trap 'rm -rf -- "$work"' EXIT
      curl -fsSL --retry 3 -o "$work/$file" "$BASE/$upstream" && cmp -s "$work/$file" "$DB/$file"
    ); then
      echo "  same file as the upstream's latest: accepted"
    else
      echo "  older than $MAX_DAYS days: run tools/update-geoip.sh and commit the files"
      failed=1
    fi
  done <<< "$report"
  exit "$failed"
fi

work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
chmod 755 "$work"
curl -fsSL --retry 3 -o "$work/CC0-Country.mmdb" "$BASE/user-country.mmdb"
curl -fsSL --retry 3 -o "$work/PDDL-ASN.mmdb" "$BASE/iptoasn-asn.mmdb"
chmod 644 "$work"/*.mmdb
check "$work"
cp "$work/CC0-Country.mmdb" "$work/PDDL-ASN.mmdb" "$DB/"
echo "Updated $DB"
