#!/usr/bin/env bash
# End-to-end OAuth test against the sandbox, as an MCP client does it:
# 401 -> discovery -> registration -> FreeScout login -> consent -> code + PKCE -> token -> tool call
# -> refresh -> reuse of a used refresh token (must revoke everything) -> revocation.
# Usage: oauth-flow.sh [admin|agent]   (logins from "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}")
set -u
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
B=$FREESCOUT_SANDBOX_URL
if [ "${1:-agent}" = admin ]; then EMAIL=$FREESCOUT_SANDBOX_ADMIN_EMAIL; PASS=$FREESCOUT_SANDBOX_ADMIN_PASSWORD; else EMAIL=$FREESCOUT_SANDBOX_AGENT_EMAIL; PASS=$FREESCOUT_SANDBOX_AGENT_PASSWORD; fi
J=$(mktemp); trap 'rm -f $J' EXIT
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
jget() { python3 -c "import json,sys; print(json.load(sys.stdin)$1)"; }

echo "1. 401 points to the metadata"
# Before FreeScout has answered a discovery route itself, the plain path (also served as a static file).
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}
(cd "$APP" && php artisan cache:forget webdadosmcpconnector_routed_discovery >/dev/null 2>&1 || php artisan tinker --execute="Cache::forget('webdadosmcpconnector_routed_discovery');" >/dev/null 2>&1)
h=$(curl -s -D - -o /dev/null -X POST $B/mcp-connector)
echo "$h" | grep -qi 'resource_metadata="'"$B"'/.well-known/oauth-protected-resource"' && ok "WWW-Authenticate before routed discovery: plain path" || fail "WWW-Authenticate: $h"
plain=$(curl -s $B/.well-known/oauth-protected-resource)
h=$(curl -s -D - -o /dev/null -X POST $B/mcp-connector)
echo "$h" | grep -qi 'resource_metadata="'"$B"'/.well-known/oauth-protected-resource/mcp-connector"' && ok "WWW-Authenticate after routed discovery: connector path" || fail "WWW-Authenticate: $h"

echo "2. Discovery"
prm=$(curl -s $B/.well-known/oauth-protected-resource/mcp-connector); as=$(echo "$prm" | jget "['authorization_servers'][0]")
[ "$(echo "$prm" | jget "['resource']")" = "$B/mcp-connector" ] && ok "resource metadata names the endpoint" || fail "resource metadata: $prm"
[ "$plain" = "$prm" ] && ok "plain path answers the same" || fail "plain path differs"
meta=$(curl -s $as/.well-known/oauth-authorization-server)
reg=$(echo "$meta" | jget "['registration_endpoint']"); authz=$(echo "$meta" | jget "['authorization_endpoint']"); tok=$(echo "$meta" | jget "['token_endpoint']"); rev=$(echo "$meta" | jget "['revocation_endpoint']")
[ -n "$tok" ] && ok "metadata ($as)" || fail "metadata"

echo "3. Registration"
REDIR=http://127.0.0.1:33418/callback
client=$(curl -s -X POST $reg -H 'Content-Type: application/json' -d '{"client_name":"Flow test","redirect_uris":["'$REDIR'"],"token_endpoint_auth_method":"none","grant_types":["authorization_code","refresh_token"]}')
CID=$(echo "$client" | jget "['client_id']") && ok "client $CID" || fail "register: $client"

echo "4. Authorization with PKCE, behind the FreeScout login"
VER=$(head -c 48 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n' | cut -c1-64)
CH=$(printf '%s' "$VER" | openssl dgst -binary -sha256 | base64 | tr '+/' '-_' | tr -d '=\n')
Q="response_type=code&client_id=$CID&redirect_uri=$(python3 -c "import urllib.parse;print(urllib.parse.quote('$REDIR',safe=''))")&code_challenge=$CH&code_challenge_method=S256&state=xyz123&scope=read%20write&resource=$(python3 -c "import urllib.parse;print(urllib.parse.quote('$B/mcp-connector',safe=''))")"
loc=$(curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' "$authz?$Q")
[[ "$loc" == */login ]] && ok "not logged in: sent to $loc" || fail "expected login redirect, got '$loc'"
csrf=$(curl -s -c $J -b $J $B/login | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
loc=$(curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' -X POST $B/login --data-urlencode "_token=$csrf" --data-urlencode "email=$EMAIL" --data-urlencode "password=$PASS")
[[ "$loc" == *"/oauth/mcp-connector/authorize"* ]] && ok "after login: back to the consent screen" || fail "after login went to '$loc'"
page=$(curl -s -c $J -b $J -D $J.h "$authz?$Q")
echo "$page" | grep -q "127.0.0.1" && echo "$page" | grep -q "Flow test" && ok "consent screen shows app and redirect host" || fail "consent page"
# FreeScout sends its Content-Security-Policy as a <meta> tag in the page.
echo "$page" | grep -o 'http-equiv="Content-Security-Policy"[^>]*' | grep -q "form-action 'self' http://127.0.0.1:\*" && ok "CSP form-action allows the app's redirect" || fail "CSP: $(echo "$page" | grep -o "form-action[^;]*")"
csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' -X POST $authz --data-urlencode "_token=$csrf" --data-urlencode "response_type=code" --data-urlencode "client_id=$CID" --data-urlencode "redirect_uri=$REDIR" --data-urlencode "code_challenge=$CH" --data-urlencode "code_challenge_method=S256" --data-urlencode "state=xyz123" --data-urlencode "scope=read write" --data-urlencode "resource=$B/mcp-connector" "$@"; }
loc=$(post --data-urlencode "decision=deny")
[[ "$loc" == "$REDIR?error=access_denied"*"state=xyz123"* ]] && ok "deny goes back with access_denied" || fail "deny: $loc"
loc=$(post --data-urlencode "decision=allow" --data-urlencode "scopes[]=write" --data-urlencode "scopes[]=send")
CODE=$(python3 -c "import urllib.parse as u;q=u.parse_qs(u.urlparse('$loc').query);print(q.get('code',[''])[0] if q.get('state')==['xyz123'] and q.get('iss')==['$B'] else '')")
[ -n "$CODE" ] && ok "allow gives a code, with state and iss" || fail "allow: $loc"

echo "5. Token"
bad=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=wrongwrongwrongwrongwrongwrongwrongwrongwrongwrong)
echo "$bad" | grep -q invalid_grant && ok "wrong verifier refused" || fail "wrong verifier: $bad"
again=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=$VER)
echo "$again" | grep -q invalid_grant && ok "code is single use (burnt by the failed attempt)" || fail "code reuse: $again"
# New code for the real exchange.
page=$(curl -s -c $J -b $J "$authz?$Q"); csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
loc=$(post --data-urlencode "decision=allow"); CODE=$(python3 -c "import urllib.parse as u;print(u.parse_qs(u.urlparse('$loc').query)['code'][0])")
t1=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=$VER -d resource=$B/mcp-connector)
AT=$(echo "$t1" | jget "['access_token']"); RT=$(echo "$t1" | jget "['refresh_token']"); echo "  scope granted: $(echo "$t1" | jget "['scope']")"
[ -n "$AT" ] && ok "access and refresh tokens" || fail "token: $t1"

echo "6. Tool call with the access token"
w=$(curl -s -X POST $B/mcp-connector -H "Authorization: Bearer $AT" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami","arguments":{}}}')
echo "$w" | grep -q "$EMAIL" && ok "whoami as $EMAIL" || fail "whoami: $w"

echo "7. Refresh rotation"
t2=$(curl -s -X POST $tok -d grant_type=refresh_token -d refresh_token=$RT -d client_id=$CID); AT2=$(echo "$t2" | jget "['access_token']"); RT2=$(echo "$t2" | jget "['refresh_token']")
[ -n "$AT2" ] && ok "refresh gives new tokens" || fail "refresh: $t2"
re=$(curl -s -X POST $tok -d grant_type=refresh_token -d refresh_token=$RT -d client_id=$CID)
echo "$re" | grep -q invalid_grant && ok "used refresh token refused" || fail "reuse: $re"
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST $B/mcp-connector -H "Authorization: Bearer $AT2" -d '{"jsonrpc":"2.0","id":1,"method":"ping"}')
[ "$code" = 401 ] && ok "reuse revoked the whole sign-in (new access token now 401)" || fail "after reuse, access token gave $code"

echo "8. Revocation"
loc=$(post --data-urlencode "decision=allow" 2>/dev/null); page=$(curl -s -c $J -b $J "$authz?$Q"); csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
loc=$(post --data-urlencode "decision=allow"); CODE=$(python3 -c "import urllib.parse as u;print(u.parse_qs(u.urlparse('$loc').query)['code'][0])")
t3=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=$VER); AT3=$(echo "$t3" | jget "['access_token']"); RT3=$(echo "$t3" | jget "['refresh_token']")
curl -s -o /dev/null -X POST $rev -d token=$RT3 -d client_id=$CID
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST $B/mcp-connector -H "Authorization: Bearer $AT3" -d '{"jsonrpc":"2.0","id":1,"method":"ping"}')
[ "$code" = 401 ] && ok "revoking the refresh token also ends its access token" || fail "after revoke: $code"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
