#!/usr/bin/env bash
# Discovery through Apache with FreeScout's app folder as the web root, as many installs (and
# freescout.webdados.pt) serve it: FreeScout's root .htaccess keeps every path containing
# ".well-known" away from the application, so those are served from the static files or not at
# all. PHP's built-in server, used by the other suites, cannot show this.
# Needs the same install served by Apache at $FREESCOUT_SANDBOX_APACHE_URL (default http://127.0.0.1:8897).
set -u
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
B=$FREESCOUT_SANDBOX_URL; A=${FREESCOUT_SANDBOX_APACHE_URL:-http://127.0.0.1:8897}
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
norm() { python3 -c 'import json,sys; print(json.dumps(json.load(sys.stdin), sort_keys=True))' 2>/dev/null; }

echo "1. The 401 points to an address Apache routes to FreeScout"
[ "$(code $A/login)" = 200 ] || { echo "  FAIL Apache does not serve FreeScout at $A"; exit 1; }
h=$(curl -s -D - -o /dev/null -X POST $A/mcp-connector)
url=$(echo "$h" | grep -io 'resource_metadata="[^"]*"' | sed 's/.*="//;s/"$//')
[ -n "$url" ] && ok "WWW-Authenticate names $url" || fail "no resource_metadata: $h"
path=${url#$B}
[ "$(code $A$path)" = 200 ] && ok "$path: 200 through Apache" || fail "$path: $(code $A$path) through Apache"
prm=$(curl -s $A$path | norm)
[ "$(echo "$prm" | python3 -c 'import json,sys; print(json.load(sys.stdin)["resource"])')" = "$B/mcp-connector" ] && ok "it names the connector as the resource" || fail "metadata: $prm"
[ "$(code -X OPTIONS -H 'Origin: https://claude.ai' -H 'Access-Control-Request-Method: GET' $A$path)" -lt 300 ] && ok "CORS preflight answered" || fail "preflight on $path"

echo "2. The /.well-known addresses still answer, from the static files"
for p in oauth-protected-resource oauth-authorization-server openid-configuration; do
  [ "$(code $A/.well-known/$p)" = 200 ] && ok "/.well-known/$p: 200" || fail "/.well-known/$p: $(code $A/.well-known/$p)"
done
[ "$(curl -s $A/.well-known/oauth-protected-resource | norm)" = "$prm" ] && ok "plain path: same document" || fail "plain path differs"

echo "3. Authorization server metadata at the issuer's own address (RFC 8414 path insertion)"
as=$(echo "$prm" | python3 -c 'import json,sys; print(json.load(sys.stdin)["authorization_servers"][0])')
[ "$as" = "$B/oauth/mcp-connector" ] && ok "issuer is the connector's own path" || fail "issuer: $as"
for p in oauth-authorization-server openid-configuration; do
  path=/.well-known/$p/oauth/mcp-connector
  [ "$(code $A$path)" = 200 ] && ok "$path: 200 through Apache" || fail "$path: $(code $A$path) through Apache"
  [ "$(curl -s $A$path | python3 -c 'import json,sys; print(json.load(sys.stdin)["issuer"])')" = "$as" ] && ok "  names the issuer" || fail "  issuer differs"
  curl -s -D - -o /dev/null $A$path | grep -qi '^content-type: application/json' && ok "  served as JSON" || fail "  not JSON"
  curl -s -D - -o /dev/null $A$path | grep -qi '^access-control-allow-origin: \*' && ok "  open CORS" || fail "  no CORS"
done

echo "4. A tool call through Apache"
r=$(curl -s -X POST $A/mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_TOKEN" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami","arguments":{}}}')
echo "$r" | grep -q "$FREESCOUT_SANDBOX_AGENT_EMAIL" && ok "whoami with a token" || fail "$r"

[ "$FAILED" = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
