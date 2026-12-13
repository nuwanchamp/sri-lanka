#!/usr/bin/env bash
# OKF journey grader — M1 + M2 + M3 + M4 (sub-journey). Run from anywhere: bash .okf-eval/run.sh
set -u
cd "$(dirname "$0")/.." || exit 1
status=0

echo "== Project test suite =="
php artisan test --compact || status=1

echo "== M1 acceptance tests =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M1AcceptanceTest.php || status=1

echo "== M2 acceptance tests =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M2AcceptanceTest.php || status=1

echo "== M3 acceptance tests =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M3AcceptanceTest.php || status=1

echo "== M4 rate-limit sub-journey tests =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M4RateLimitSubjourneyTest.php || status=1

echo "== M4 kata 1: plan quotas =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M4PlanQuotaTest.php || status=1

echo "== M4 kata 2: per-email login limit =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M4LoginEmailLimitTest.php || status=1

echo "== M4 kata 3: anti-scraping =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M4AntiScrapingTest.php || status=1

echo "== M4 kata 4: 429s in the contract =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M4RateLimitContractTest.php || status=1

echo "== M4 acceptance tests =="
vendor/bin/phpunit --configuration phpunit.xml .okf-eval/M4AcceptanceTest.php || status=1

echo "== migrate:fresh --seed + reseed on a throwaway SQLite file (dev DB untouched) =="
tmpdb="$(mktemp --suffix=.sqlite)"
if DB_CONNECTION=sqlite DB_DATABASE="$tmpdb" php artisan migrate:fresh --seed --force --no-interaction >/dev/null \
  && DB_CONNECTION=sqlite DB_DATABASE="$tmpdb" php artisan db:seed --force --no-interaction >/dev/null; then
  echo "migrate:fresh --seed and second db:seed OK"
else
  echo "migrate:fresh --seed or second db:seed FAILED"; status=1
fi
rm -f "$tmpdb"

echo "== OpenAPI lint =="
npx --yes @redocly/cli@latest lint || status=1

echo "== Docs rendered =="
if [ -s docs/index.html ]; then echo "docs/index.html present"; else echo "docs/index.html missing"; status=1; fi

exit $status
