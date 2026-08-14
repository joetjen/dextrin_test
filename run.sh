#!/usr/bin/env bash
# Cross-language round-trip test: dextrin (Elixir), node-dextrin, and
# php-dextrin each get a turn decoding/re-encoding data/all-types.dxn,
# in a fresh, randomly chosen order every run -- see README.md for the
# full pipeline this walks through.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DATA_DXN="$ROOT/data/all-types.dxn"
SCHEMA="$ROOT/data/schema.dxns"

SETUP=0
for arg in "$@"; do
  [ "$arg" = "--setup" ] && SETUP=1
done

ARTIFACTS="$ROOT/artifacts"
# Cleared here, at the *start* of a run, not on exit -- so a run's own
# temp files (and a failed run's partial ones) stick around afterward
# for inspection, and only get swept away once the next run begins.
rm -rf "$ARTIFACTS"
mkdir -p "$ARTIFACTS"
TMP="$ARTIFACTS"

run_elixir() { (cd "$ROOT/elixir" && mix run scripts/run.exs -- "$@"); }
run_node()   { (cd "$ROOT/node" && node run.mjs "$@"); }
run_php()    { (cd "$ROOT/php" && php run.php "$@"); }

setup_elixir() { (cd "$ROOT/elixir" && mix deps.get); }
setup_node()   { (cd "$ROOT/node" && npm install); }
setup_php()    { (cd "$ROOT/php" && composer install); }

if [ "$SETUP" = "1" ] || [ ! -d "$ROOT/elixir/deps" ] || [ ! -d "$ROOT/node/node_modules" ] || [ ! -d "$ROOT/php/vendor" ]; then
  echo "== Installing dependencies for all three runners =="
  setup_elixir
  setup_node
  setup_php
fi

# Fisher-Yates shuffle of the three (name, command) pairs -- no `shuf`
# dependency (not guaranteed present on every platform), just $RANDOM.
names=(elixir node php)
commands=(run_elixir run_node run_php)
count=${#names[@]}
for ((i = count - 1; i > 0; i--)); do
  j=$((RANDOM % (i + 1)))
  tmp_name="${names[i]}"; names[i]="${names[j]}"; names[j]="$tmp_name"
  tmp_cmd="${commands[i]}"; commands[i]="${commands[j]}"; commands[j]="$tmp_cmd"
done

start_name="${names[0]}"; start_cmd="${commands[0]}"
relay_name="${names[1]}"; relay_cmd="${commands[1]}"
finish_name="${names[2]}"; finish_cmd="${commands[2]}"

echo "== Order this run: start=$start_name, relay=$relay_name, finish=$finish_name =="

echo
echo "== [$start_name] start: read schema + data/all-types.dxn, pretty-print, write tempA.dxn + tempA.dxnb =="
"$start_cmd" start \
  --schema "$SCHEMA" \
  --original "$DATA_DXN" \
  --out-dxn "$TMP/a.dxn" \
  --out-dxnb "$TMP/a.dxnb"

echo
echo "== [$relay_name] relay: read tempA.dxn + tempA.dxnb, compare, pretty-print, write tempB.dxn + tempB.dxnb =="
"$relay_cmd" relay \
  --schema "$SCHEMA" \
  --in-dxn "$TMP/a.dxn" \
  --in-dxnb "$TMP/a.dxnb" \
  --out-dxn "$TMP/b.dxn" \
  --out-dxnb "$TMP/b.dxnb"

echo
echo "== [$finish_name] finish: read tempB.dxn + tempB.dxnb, compare, pretty-print, write final.dxn, compare to original =="
"$finish_cmd" finish \
  --schema "$SCHEMA" \
  --in-dxn "$TMP/b.dxn" \
  --in-dxnb "$TMP/b.dxnb" \
  --original "$DATA_DXN" \
  --final-dxn "$TMP/final.dxn"

echo
echo "All steps completed successfully ($start_name -> $relay_name -> $finish_name) -- round trip verified across dextrin, node-dextrin, and php-dextrin."
echo "Artifacts from this run are kept in $ARTIFACTS -- the next run clears them first."
