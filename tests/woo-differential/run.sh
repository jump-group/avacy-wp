#!/usr/bin/env bash
# Banco di prova differenziale del checkout WooCommerce: gli stessi scenari sul plugin WP Avacy 1.5.2 (zip pubblico)
# e sulla versione di questa cartella (zip costruito con i soli file distribuiti), su WooCommerce recente e vecchio.
# Tutto locale: WordPress Playground, archivio finto (mu-plugin di prova), nessun SaaS, nessun dato reale.
#
# Uso, dalla cartella services/wp-plugin:   bash tests/woo-differential/run.sh [altri argomenti per Playwright]
# Esito: tests/woo-differential/out/ (risultati grezzi per versione, log, tabella.md); codice 1 se la garanzia non regge.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PLUGIN_DIR="$(cd "$HERE/../.." && pwd)"
OUT="${AVACY_DIFF_OUT:-$HERE/out}"
RUN_DIR="${AVACY_DIFF_RUN_DIR:-$(mktemp -d)}"
CACHE_DIR="${XDG_CACHE_HOME:-$HOME/.cache}/avacy-woo-diff"
PORT_BASE="${AVACY_DIFF_PORT:-9471}"
# negozi: WooCommerce:WordPress:PHP[:scenari], separati da spazi. Gli scenari (id separati da virgola) limitano il giro.
# Su WooCommerce 8.5.2 solo i casi principali: il giro completo e' su 11.3.1.
SHOPS="${AVACY_DIFF_SHOPS:-11.3.1:7.1.4:8.3 8.5.2:6.4.15:8.1:C1,C5,C6,C8,C10,E1,E2,E3,B1,B3,B4,B5,B7,A1,R1,R2,X1,X2,X3,X4,X5,V1,V2,V3,V4,T1,T2,T3,T4,T5}"
# zip pubblici a versione fissa: slug.versione e sha256
ZIPS=(
  "avacy.1.5.2 fcfe18dfb5babe122172958488e9c80f49f2231a17ad12ee4b74dc04fca0178b"
  "woocommerce.11.3.1 1502600c738840f7f9ebfa2f11e1aaff087221a5fc5a2006c51be2d874ae2a09"
  "woocommerce.8.5.2 263067cd011103c707a33a57b53b9f9382baed9d8762fa70163722e88b8acffa"
  "woo-checkout-field-editor-pro.2.2.1 05a8f4c0c17a9888b487339080c8876b868e087fd81d873f2881e0731149780a"
  "fluid-checkout.5.0.1 d5db5e7419c14cae0da85871427fc4a7e9584edda3bffa7156e2e248b046b394"
  "mailchimp-for-wp.4.15.0 1da07a954c0f538818f4a3815813013350b1f3d45fccdce8e1bd0acb5b33aa57"
  "cartflows.3.3.4 b27a55872501823f52552b64a518967bc13c2c955527bad86ef94aae50e43dae"
)
THIRD_PARTY=(woo-checkout-field-editor-pro fluid-checkout mailchimp-for-wp cartflows)

say() { printf '\n▶ %s\n' "$*"; }
kill_tree() { local c; for c in $(pgrep -P "$1" 2>/dev/null); do kill_tree "$c"; done; [ "$1" = "$$" ] || kill "$1" 2>/dev/null || true; }
cleanup() { local code=$?; kill_tree $$; [ -z "${AVACY_DIFF_KEEP:-}" ] && rm -rf "$RUN_DIR"; exit "$code"; }
trap cleanup EXIT
trap 'exit 130' INT

say "Zip pubblici (cache: $CACHE_DIR)"
mkdir -p "$CACHE_DIR" "$OUT" "$RUN_DIR"/{old,new,plugins,mu-plugins}
for entry in "${ZIPS[@]}"; do
  read -r name sha <<<"$entry"
  zip="$CACHE_DIR/$name.zip"
  [ -f "$zip" ] || curl -sSfLo "$zip" "https://downloads.wordpress.org/plugin/$name.zip"
  echo "$sha  $zip" | shasum -a 256 -c --quiet - || { echo "hash diverso: $zip" >&2; exit 1; }
done

say "Versione vecchia (zip 1.5.2) e nuova (file distribuiti, come DEVELOPMENT.md «What gets deployed»)"
unzip -q "$CACHE_DIR/avacy.1.5.2.zip" -d "$RUN_DIR/old"
mkdir -p "$RUN_DIR/new/avacy"
(cd "$PLUGIN_DIR" && cp -R avacy.php readme.md changelog.md src vendor assets styles languages composer.json composer.lock package.json rector.php "$RUN_DIR/new/avacy/")
rm -f "$OUT/avacy-nuova.zip" "$OUT"/risultati-*.json
(cd "$RUN_DIR/new" && zip -qr "$OUT/avacy-nuova.zip" avacy)
for slug in "${THIRD_PARTY[@]}"; do
  unzip -q "$(ls "$CACHE_DIR/$slug".*.zip | head -1)" -d "$RUN_DIR/plugins"
done
cp "$PLUGIN_DIR"/tests/fixtures/mu-plugins/*.php "$HERE"/mu-plugins/*.php "$RUN_DIR/mu-plugins/"

# Un negozio con una versione: Playground, scenari, poi spento. Gira in parallelo agli altri.
run_one() {
  local wc=$1 wp=$2 php=$3 only=$4 version=$5 port=$6 other pid ready=0 rc=1
  local dir="$RUN_DIR/shop-$wc-$version"
  shift 6
  other=$([ "$version" = old ] && echo new || echo old)
  mkdir -p "$dir/cache"
  cp "$CACHE_DIR/woocommerce.$wc.zip" "$dir/cache/woocommerce.zip"
  # WooCommerce 8.x: ordini nelle tabelle dei post (archiviazione classica), per provare anche quella
  local hpos="update_option('woocommerce_custom_orders_table_enabled', 'yes')"
  case "$wc" in 8.*) hpos="update_option('woocommerce_custom_orders_table_enabled', 'no'); update_option('woocommerce_custom_orders_table_data_sync_enabled', 'no')" ;; esac
  cat >"$dir/blueprint.json" <<BLUEPRINT
{
  "preferredVersions": { "php": "$php", "wp": "$wp" },
  "login": true,
  "steps": [
    { "step": "defineWpConfigConsts", "method": "rewrite-wp-config", "consts": { "WP_HTTP_BLOCK_EXTERNAL": true, "DISALLOW_FILE_EDIT": true, "DISALLOW_FILE_MODS": true } },
    { "step": "installPlugin", "pluginData": { "resource": "vfs", "path": "/avacy-cache/woocommerce.zip" } },
    { "step": "activatePlugin", "pluginPath": "avacy/avacy.php" },
    { "step": "setSiteOptions", "options": {
      "avacy_webspace_key": "test-harness|11111111-1111-1111-1111-111111111111", "avacy_show_banner": "off",
      "avacy_test_harness_enabled": "on", "avacy_test_woo_enabled": "on", "avacy_test_woo_diff": "on",
      "permalink_structure": "/%postname%/" } },
    { "step": "runPHP", "code": "<?php require '/wordpress/wp-load.php'; require '/avacy-fixtures/seed-woo-forms.php'; update_option('woocommerce_bacs_settings', ['enabled' => 'yes', 'title' => 'Bonifico']); update_option('woocommerce_cheque_settings', ['enabled' => 'yes', 'title' => 'Assegno']); $hpos; flush_rewrite_rules();" }
  ]
}
BLUEPRINT
  echo "▶ WooCommerce $wc (WordPress $wp, PHP $php), plugin WP Avacy $version, porta $port"
  npm_config_prefer_offline=true npm_config_update_notifier=false npx --yes @wp-playground/cli@3.1.58 server \
    --blueprint="$dir/blueprint.json" --port="$port" --wp="$wp" --php="$php" \
    --mount-before-install="$dir/cache:/avacy-cache" \
    --mount="$RUN_DIR/$version/avacy:/wordpress/wp-content/plugins/avacy" \
    --mount="$RUN_DIR/$other/avacy:/wordpress/wp-content/plugins/avacy-alt" \
    --mount="$RUN_DIR/plugins/woo-checkout-field-editor-pro:/wordpress/wp-content/plugins/woo-checkout-field-editor-pro" \
    --mount="$RUN_DIR/plugins/fluid-checkout:/wordpress/wp-content/plugins/fluid-checkout" \
    --mount="$RUN_DIR/plugins/mailchimp-for-wp:/wordpress/wp-content/plugins/mailchimp-for-wp" \
    --mount="$RUN_DIR/plugins/cartflows:/wordpress/wp-content/plugins/cartflows" \
    --mount="$RUN_DIR/mu-plugins:/wordpress/wp-content/mu-plugins" \
    --mount="$PLUGIN_DIR/tests/fixtures:/avacy-fixtures" >"$OUT/playground-$wc-$version.log" 2>&1 &
  pid=$!
  for _ in $(seq 1 "${AVACY_DIFF_WAIT:-600}"); do
    # pronto solo a blueprint finito: il comando del banco risponde in JSON (dopo l'accesso automatico di Playground)
    curl -sL -m 30 -c "$dir/cookies" -b "$dir/cookies" "http://127.0.0.1:$port/avacy-diff/order/" 2>/dev/null | grep -q '"id"' && { ready=1; break; }
    kill -0 "$pid" 2>/dev/null || break
    sleep 1
  done
  if [ "$ready" = 1 ]; then
    local grep=()
    [ -n "$only" ] && grep=(--grep "($(echo "$only" | sed 's/,/|/g')) ")
    rc=0
    DIFF_BASE_URL="http://127.0.0.1:$port" DIFF_VERSION="$version" DIFF_WC="$wc" DIFF_OUT="$OUT/risultati-$wc-$version.json" \
      npx playwright test -c "$HERE/playwright.config.ts" --output "$dir/test-results" "${grep[@]+"${grep[@]}"}" "$@" \
      >"$OUT/playwright-$wc-$version.log" 2>&1 || rc=$?
  else
    echo "Playground non pronto: $OUT/playground-$wc-$version.log" >&2
  fi
  kill_tree "$pid"
  wait "$pid" 2>/dev/null || true
  echo "◀ WooCommerce $wc, $version: $(grep -E '^\s+[0-9]+ (passed|failed|skipped|did not run)' "$OUT/playwright-$wc-$version.log" 2>/dev/null | tr -s ' \n' ' ')"
  return $rc
}

port=$PORT_BASE
pids=()
for shop in $SHOPS; do
  IFS=: read -r wc wp php only <<<"$shop"
  for version in old new; do
    run_one "$wc" "$wp" "$php" "${only:-}" "$version" "$port" "$@" &
    pids+=($!)
    port=$((port + 1))
  done
done
for p in "${pids[@]}"; do wait "$p" || echo "un giro con scenari falliti (vedi i log in $OUT)"; done

say "Confronto"
node "$HERE/compare.mjs" "$OUT"
