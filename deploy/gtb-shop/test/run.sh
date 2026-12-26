#!/bin/sh
# Starts the shop with a stand-in for GTB and runs the browser test. Removes everything afterwards.
#   WOOCOMMERCE_ZIP=/path/to/woocommerce.zip deploy/gtb-shop/test/run.sh
# KEEP=1 leaves the shop running at http://localhost:3020.
set -eu
cd "$(dirname "$0")/.."
[ ! -e .env ] || { echo "Nicht neben einer echten Installation ausführen: .env gefunden." >&2; exit 1; }
work=$(mktemp -d)
mkdir gtb
openssl ecparam -name prime256v1 -genkey -noout -out gtb/seal-key.pem
openssl ec -in gtb/seal-key.pem -pubout -out gtb/seal-public.pem 2>/dev/null
chmod 644 gtb/seal-key.pem
export COMPOSE_PROJECT_NAME=gtb-shop-test PLUGIN_DIR=../../plugins/gtb-checkout SHOP_URL=http://localhost:3020 \
	GTB_ORIGIN=http://mock-gtb:8125 GTB_INVOICE_ORIGIN=http://mock-gtb:8125 GTB_SEAL_ID=GS-7K4M2-Q9XTB-3HR8W-N5C1E WORDPRESS_VERSION=7.1 WOOCOMMERCE_VERSION=11.4.1 \
	LISTEN_ADDRESS=127.0.0.1 PUBLIC_HOST=shop.invalid PROXY_ADDRESS=127.0.0.1 GTB_HOST=gtb.invalid GTB_ADDRESS=127.0.0.1 \
	DB_PASSWORD=test ADMIN_PASSWORD=test ADMIN_ADDRESS=192.0.2.7
dc() { docker compose -f compose.yaml -f test/compose.test.yaml "$@"; }
[ -n "${KEEP:-}" ] || trap 'dc --profile tools down -v >/dev/null 2>&1; rm -rf gtb "$work"' EXIT
dc up -d --wait
dc run --rm tools sh /setup/setup.sh
SHOTS="${SHOTS:-$work}" node test/shop.test.js
