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
h=$(curl -s -D - -o /dev/null -X POST $B/webdados-mcp-connector)
echo "$h" | grep -qi 'resource_metadata="'"$B"'/webdados-mcp-connector/oauth-protected-resource"' && ok "WWW-Authenticate" || fail "WWW-Authenticate: $h"

echo "2. Discovery"
prm=$(curl -s $B/webdados-mcp-connector/oauth-protected-resource); as=$(echo "$prm" | jget "['authorization_servers'][0]")
[ "$(echo "$prm" | jget "['resource']")" = "$B/webdados-mcp-connector" ] && ok "resource metadata names the endpoint" || fail "resource metadata: $prm"
for p in .well-known/oauth-protected-resource/webdados-mcp-connector; do
  [ "$(curl -s $B/$p | python3 -c 'import json,sys; print(json.dumps(json.load(sys.stdin), sort_keys=True))')" = "$(echo "$prm" | python3 -c 'import json,sys; print(json.dumps(json.load(sys.stdin), sort_keys=True))')" ] && ok "/$p answers the same" || fail "/$p differs"
done
[ "$as" = "$B/oauth/webdados-mcp-connector" ] && ok "authorization server is the connector's own path" || fail "authorization server: $as"
# RFC 8414: /.well-known/oauth-authorization-server inserted between the origin and the issuer's path.
asmeta=$(python3 -c "import urllib.parse as u;p=u.urlparse('$as');print(p.scheme+'://'+p.netloc+'/.well-known/oauth-authorization-server'+p.path)")
meta=$(curl -s $asmeta)
[ "$(echo "$meta" | jget "['issuer']")" = "$as" ] && ok "metadata at $asmeta names that issuer" || fail "metadata issuer: $meta"
norm() { python3 -c 'import json,sys; print(json.dumps(json.load(sys.stdin), sort_keys=True))'; }
for p in .well-known/openid-configuration/oauth/webdados-mcp-connector oauth/webdados-mcp-connector/.well-known/openid-configuration; do
  [ "$(curl -s $B/$p | norm)" = "$(echo "$meta" | norm)" ] && ok "/$p answers the same" || fail "/$p differs"
done
for p in .well-known/oauth-protected-resource .well-known/oauth-authorization-server .well-known/openid-configuration; do
  [ "$(curl -s -o /dev/null -w '%{http_code}' $B/$p)" = 404 ] && ok "/$p is left to others (404)" || fail "/$p still answered"
done
reg=$(echo "$meta" | jget "['registration_endpoint']"); authz=$(echo "$meta" | jget "['authorization_endpoint']"); tok=$(echo "$meta" | jget "['token_endpoint']"); rev=$(echo "$meta" | jget "['revocation_endpoint']")
[ -n "$tok" ] && ok "metadata ($as)" || fail "metadata"

echo "3. Registration"
REDIR=http://127.0.0.1:33418/callback
client=$(curl -s -X POST $reg -H 'Content-Type: application/json' -d '{"client_name":"Flow test","redirect_uris":["'$REDIR'"],"token_endpoint_auth_method":"none","grant_types":["authorization_code","refresh_token"]}')
CID=$(echo "$client" | jget "['client_id']") && ok "client $CID" || fail "register: $client"

echo "4. Authorization with PKCE, behind the FreeScout login"
VER=$(head -c 48 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n' | cut -c1-64)
CH=$(printf '%s' "$VER" | openssl dgst -binary -sha256 | base64 | tr '+/' '-_' | tr -d '=\n')
Q="response_type=code&client_id=$CID&redirect_uri=$(python3 -c "import urllib.parse;print(urllib.parse.quote('$REDIR',safe=''))")&code_challenge=$CH&code_challenge_method=S256&state=xyz123&scope=read%20write&resource=$(python3 -c "import urllib.parse;print(urllib.parse.quote('$B/webdados-mcp-connector',safe=''))")"
loc=$(curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' "$authz?$Q")
[[ "$loc" == */login ]] && ok "not logged in: sent to $loc" || fail "expected login redirect, got '$loc'"
csrf=$(curl -s -c $J -b $J $B/login | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
loc=$(curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' -X POST $B/login --data-urlencode "_token=$csrf" --data-urlencode "email=$EMAIL" --data-urlencode "password=$PASS")
[[ "$loc" == *"/oauth/webdados-mcp-connector/authorize"* ]] && ok "after login: back to the consent screen" || fail "after login went to '$loc'"
page=$(curl -s -c $J -b $J -D $J.h "$authz?$Q")
echo "$page" | grep -q "127.0.0.1" && echo "$page" | grep -q "Flow test" && ok "consent screen shows app and redirect host" || fail "consent page"
# FreeScout sends its Content-Security-Policy as a <meta> tag in the page.
echo "$page" | grep -o 'http-equiv="Content-Security-Policy"[^>]*' | grep -q "form-action 'self' http://127.0.0.1:\*" && ok "CSP form-action allows the app's redirect" || fail "CSP: $(echo "$page" | grep -o "form-action[^;]*")"
csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' -X POST $authz --data-urlencode "_token=$csrf" --data-urlencode "response_type=code" --data-urlencode "client_id=$CID" --data-urlencode "redirect_uri=$REDIR" --data-urlencode "code_challenge=$CH" --data-urlencode "code_challenge_method=S256" --data-urlencode "state=xyz123" --data-urlencode "scope=read write" --data-urlencode "resource=$B/webdados-mcp-connector" "$@"; }
loc=$(post --data-urlencode "decision=deny")
[[ "$loc" == "$REDIR?error=access_denied"*"state=xyz123"* ]] && ok "deny goes back with access_denied" || fail "deny: $loc"
loc=$(post --data-urlencode "decision=allow" --data-urlencode "scopes[]=write" --data-urlencode "scopes[]=send")
CODE=$(python3 -c "import urllib.parse as u;q=u.parse_qs(u.urlparse('$loc').query);print(q.get('code',[''])[0] if q.get('state')==['xyz123'] and q.get('iss')==['$B/oauth/webdados-mcp-connector'] else '')")
[ -n "$CODE" ] && ok "allow gives a code, with state and iss" || fail "allow: $loc"

echo "5. Token"
bad=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=wrongwrongwrongwrongwrongwrongwrongwrongwrongwrong)
echo "$bad" | grep -q invalid_grant && ok "wrong verifier refused" || fail "wrong verifier: $bad"
again=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=$VER)
echo "$again" | grep -q invalid_grant && ok "code is single use (burnt by the failed attempt)" || fail "code reuse: $again"
# New code for the real exchange.
page=$(curl -s -c $J -b $J "$authz?$Q"); csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
loc=$(post --data-urlencode "decision=allow"); CODE=$(python3 -c "import urllib.parse as u;print(u.parse_qs(u.urlparse('$loc').query)['code'][0])")
t1=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=$VER -d resource=$B/webdados-mcp-connector)
AT=$(echo "$t1" | jget "['access_token']"); RT=$(echo "$t1" | jget "['refresh_token']"); echo "  scope granted: $(echo "$t1" | jget "['scope']")"
[ -n "$AT" ] && ok "access and refresh tokens" || fail "token: $t1"

echo "6. Tool call with the access token"
w=$(curl -s -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $AT" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami","arguments":{}}}')
echo "$w" | grep -q "$EMAIL" && ok "whoami as $EMAIL" || fail "whoami: $w"

echo "7. Refresh rotation"
t2=$(curl -s -X POST $tok -d grant_type=refresh_token -d refresh_token=$RT -d client_id=$CID); AT2=$(echo "$t2" | jget "['access_token']"); RT2=$(echo "$t2" | jget "['refresh_token']")
[ -n "$AT2" ] && ok "refresh gives new tokens" || fail "refresh: $t2"
re=$(curl -s -X POST $tok -d grant_type=refresh_token -d refresh_token=$RT -d client_id=$CID)
echo "$re" | grep -q invalid_grant && ok "used refresh token refused" || fail "reuse: $re"
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $AT2" -d '{"jsonrpc":"2.0","id":1,"method":"ping"}')
[ "$code" = 401 ] && ok "reuse revoked the whole sign-in (new access token now 401)" || fail "after reuse, access token gave $code"

echo "8. Revocation"
loc=$(post --data-urlencode "decision=allow" 2>/dev/null); page=$(curl -s -c $J -b $J "$authz?$Q"); csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
loc=$(post --data-urlencode "decision=allow"); CODE=$(python3 -c "import urllib.parse as u;print(u.parse_qs(u.urlparse('$loc').query)['code'][0])")
t3=$(curl -s -X POST $tok -d grant_type=authorization_code -d code=$CODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=$VER); AT3=$(echo "$t3" | jget "['access_token']"); RT3=$(echo "$t3" | jget "['refresh_token']")
curl -s -o /dev/null -X POST $rev -d token=$RT3 -d client_id=$CID
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $AT3" -d '{"jsonrpc":"2.0","id":1,"method":"ping"}')
[ "$code" = 401 ] && ok "revoking the refresh token also ends its access token" || fail "after revoke: $code"

echo "9. The address used up to 0.4 keeps working"
O=$B/mcp-connector
h=$(curl -s -D - -o /dev/null -X POST $O)
echo "$h" | grep -qi 'resource_metadata="'"$O"'/oauth-protected-resource"' && ok "its 401 points to its own metadata" || fail "old 401: $h"
oprm=$(curl -s $O/oauth-protected-resource)
[ "$(echo "$oprm" | jget "['resource']")" = "$O" ] && [ "$(echo "$oprm" | jget "['authorization_servers'][0]")" = "$as" ] && ok "which names the old resource and the same issuer" || fail "old metadata: $oprm"
[ "$(curl -s $B/.well-known/oauth-protected-resource/mcp-connector | norm)" = "$(echo "$oprm" | norm)" ] && ok "path-suffixed form for it too" || fail "old suffixed differs"
OQ=$(echo "$Q" | sed "s#resource=[^&]*#resource=$(python3 -c "import urllib.parse;print(urllib.parse.quote('$O',safe=''))")#")
page=$(curl -s -c $J -b $J "$B/oauth/mcp-connector/authorize?$OQ"); echo "$page" | grep -q "Flow test" && ok "consent at the old authorize address, for the old resource" || fail "old authorize page"
csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
oloc=$(curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' -X POST $authz --data-urlencode "_token=$csrf" --data-urlencode "response_type=code" --data-urlencode "client_id=$CID" --data-urlencode "redirect_uri=$REDIR" --data-urlencode "code_challenge=$CH" --data-urlencode "code_challenge_method=S256" --data-urlencode "state=old1" --data-urlencode "scope=read" --data-urlencode "resource=$O" --data-urlencode "decision=allow")
OCODE=$(python3 -c "import urllib.parse as u;print(u.parse_qs(u.urlparse('$oloc').query).get('code',[''])[0])")
t4=$(curl -s -X POST $B/oauth/mcp-connector/token -d grant_type=authorization_code -d code=$OCODE -d client_id=$CID -d redirect_uri=$REDIR -d code_verifier=$VER -d resource=$O)
AT4=$(echo "$t4" | jget "['access_token']" 2>/dev/null); RT4=$(echo "$t4" | jget "['refresh_token']" 2>/dev/null)
[ -n "$AT4" ] && ok "token at the old token address, for the old resource" || fail "old token: $t4"
curl -s -X POST $O -H "Authorization: Bearer $AT4" -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami","arguments":{}}}' | grep -q "$EMAIL" && ok "tool call on the old endpoint" || fail "old endpoint call"
curl -s -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $AT4" -d '{"jsonrpc":"2.0","id":1,"method":"ping"}' | grep -q '"result"' && ok "the same token works on the new endpoint" || fail "token on new endpoint"
t5=$(curl -s -X POST $B/oauth/mcp-connector/token -d grant_type=refresh_token -d refresh_token=$RT4 -d client_id=$CID -d resource=$O)
echo "$t5" | grep -q access_token && ok "renewal at the old token address" || fail "old refresh: $t5"
curl -s -o /dev/null -w '%{http_code}' -X POST $B/oauth/mcp-connector/revoke -d token=$(echo "$t5" | jget "['refresh_token']") -d client_id=$CID | grep -q 200 && ok "revocation at the old address" || fail "old revoke"
uid=$(echo "$w" | python3 -c 'import json,sys,re; print(re.search(r"\"id\": ?(\d+)", json.load(sys.stdin)["result"]["content"][0]["text"]).group(1))')
r=$(curl -s -b $J -o /dev/null -w '%{redirect_url}' $B/users/$uid/mcp-connector)
[[ "$r" == *"/users/$uid/webdados-mcp-connector" ]] && ok "old profile page address redirects" || fail "profile redirect: '$r' (user $uid)"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
