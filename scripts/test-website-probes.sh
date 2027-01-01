#!/usr/bin/env bash
set -euo pipefail
# No network calls or live credentials. Stub only the transport.
fake="$(mktemp -d)"
trap 'rm -rf "$fake"' EXIT
cat >"$fake/curl" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
url="${!#}"
while [[ "$1" != --output ]]; do shift; done
body="$2"
path="/${url#https://*/}"
case "$CASE:$url" in
  denied:*|worker:*.workers.dev/*|public:https://horusmedia.net/*|cdn:https://cdn.horusmedia.net/*|no_sellers:https://cdn.horusmedia.net/*|no_sellers:*.pages.dev/*) echo '403|'; exit 0 ;;
  wrong_site:*/ar/|stale:*/lord-ai/) echo '200|'; cp website/index.html "$body"; exit 0 ;;
  redirect:*/sellers.json) echo '302|https://example.org/'; exit 0 ;;
  missing:*/publishers/) echo '404|'; exit 0 ;;
  transport:*) exit 28 ;;
esac
if [[ "$path" == /sellers.json ]]; then
  if [[ "$url" == https://cdn.* || "$url" == *.pages.dev/* ]]; then
    echo '200|'
    if [[ "$CASE" == invalid ]]; then echo '{}' > "$body"; else
      echo '{"version":"1.0","sellers":[{"seller_id":"demo","seller_type":"PUBLISHER"}]}' > "$body"
    fi
  else
    echo '302|https://cdn.horusmedia.net/sellers.json'
  fi
else
  echo '200|'
  cp "website${path}index.html" "$body"
fi
MOCK
chmod +x "$fake/curl"
export PATH="$fake:$PATH"
for CASE in normal worker public cdn denied no_sellers wrong_site stale redirect invalid missing transport; do
  export CASE
  outcome=fail
  if bash scripts/verify-main-website.sh >"$fake/log" 2>&1; then outcome=pass; fi
  case "$CASE" in normal|worker|public|cdn) expected=pass ;; *) expected=fail ;; esac
  [[ "$outcome" == "$expected" ]] || { echo "Unexpected $outcome in $CASE"; cat "$fake/log"; exit 1; }
  echo "Verified $CASE ($outcome)"
done
