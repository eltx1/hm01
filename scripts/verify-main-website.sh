#!/usr/bin/env bash
# Each route needs positive evidence. A denial on both endpoints never passes.
set -euo pipefail
worker=https://plain-truth-6412.mohamed-wahieed.workers.dev
site=https://horusmedia.net
cdn=https://cdn.horusmedia.net
project="${CLOUDFLARE_PAGES_PROJECT:-horus-media-cdn}"
[[ "$project" =~ ^[a-z0-9-]+$ ]]
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

probe() {
  local target="$1" response
  response="$(curl --silent --show-error --max-time 25 --retry 3 --retry-delay 3 \
    --output "$tmp/body" --write-out '%{http_code}|%{redirect_url}' "$target")"
  status="${response%%|*}"
  redirect="${response#*|}"
  echo "$target HTTP $status"
  if [[ "$status" == 403 ]]; then
    echo "::warning::Access denied to the GitHub runner for $target. An independent response is required."
  fi
}

for path in / /ar/ /publishers/ /lord-ai/ /privacy/ /terms/ /publisher-terms/ /sellers.json; do
  verified=0
  for base in "$worker" "$site"; do
    probe "$base$path"
    if [[ "$status" == 403 ]]; then continue; fi
    if [[ "$path" == /sellers.json ]]; then
      [[ "$status" == 302 && "$redirect" == "$cdn$path" ]] || { echo "::error::Wrong seller redirect at $base"; exit 1; }
    else
      [[ "$status" == 200 ]] || { echo "::error::Unexpected HTTP $status at $base$path"; exit 1; }
      # Cloudflare may transform mail links. Check the actual page and asset version.
      for pattern in '<h1>.*</h1>' 'href="/assets/css/style.css[^"]*"' '<link rel="canonical"[^>]*>'; do
        marker="$(grep -Eo "$pattern" "website${path}index.html")"
        [[ -n "$marker" ]] && grep -Fq -- "$marker" "$tmp/body" || { echo "::error::Content mismatch at $base$path"; exit 1; }
      done
    fi
    verified=1
  done
  [[ "$verified" == 1 ]] || { echo "::error::No verified response for $path"; exit 1; }
done

# The Worker owns the redirect. Verify the destination independently. The
# production platform workflow also compares bytes with its private snapshot.
probe "$cdn/sellers.json"
if [[ "$status" == 403 ]]; then
  probe "https://$project.pages.dev/sellers.json"
fi
[[ "$status" == 200 ]] || { echo "::error::No verified sellers.json response"; exit 1; }
node - "$tmp/body" <<'NODE'
const data = JSON.parse(require('node:fs').readFileSync(process.argv[2], 'utf8'));
if (data?.version !== '1.0' || !Array.isArray(data.sellers) || !data.sellers.length ||
    data.sellers.some(s => !String(s?.seller_id ?? '').trim() || !['PUBLISHER', 'INTERMEDIARY', 'BOTH'].includes(s?.seller_type))) {
  throw new Error('Invalid sellers.json contract');
}
console.log('Verified sellers.json contract.');
NODE
