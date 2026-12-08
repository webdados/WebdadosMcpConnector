#!/usr/bin/env bash
# Client ID Metadata Documents: the sign-in Claude and ChatGPT do with their published documents
# (fetched for real), up to a working token,
# and the documents and addresses that must be refused. Needs internet access.
set -u
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; B=$FREESCOUT_SANDBOX_URL
J=$(mktemp); trap 'rm -f $J' EXIT
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
jget() { python3 -c "import json,sys; print(json.load(sys.stdin)$1)"; }
enc() { python3 -c "import urllib.parse,sys;print(urllib.parse.quote(sys.argv[1],safe=''))" "$1"; }
CLAUDE=https://claude.ai/oauth/mcp-oauth-client-metadata; CB=https://claude.ai/api/mcp/auth_callback
CHATGPT=https://chatgpt.com/oauth/client.json; CHATGPT_CB=https://chatgpt.com/connector_platform_oauth_redirect
FAKE=https://example.com/cimd/
q "delete from webdadosmcpconnector_oauth_clients where client_id like 'https://%'"
php_app "\Option::set('mcptesthooks.cimd', json_encode([
  '${FAKE}wrong-id' => json_encode(['client_id' => 'https://example.com/other', 'redirect_uris' => ['https://example.com/cb']]),
  '${FAKE}secret'   => json_encode(['client_id' => '${FAKE}secret', 'redirect_uris' => ['https://example.com/cb'], 'token_endpoint_auth_method' => 'client_secret_basic']),
  '${FAKE}chatgpt'  => json_encode(['client_id' => '${FAKE}chatgpt', 'redirect_uris' => ['https://example.com/cb'], 'token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt']]),
  '${FAKE}no-public' => json_encode(['client_id' => '${FAKE}no-public', 'redirect_uris' => ['https://example.com/cb'], 'token_endpoint_auth_methods_supported' => ['private_key_jwt']]),
  '${FAKE}http-cb'  => json_encode(['client_id' => '${FAKE}http-cb', 'redirect_uris' => ['http://example.com/cb']]),
  '${FAKE}ok'       => json_encode(['client_id' => '${FAKE}ok', 'client_name' => '<b>Test</b> app', 'redirect_uris' => ['https://example.com/cb']]),
]));"

echo "1. metadata"
curl -s -o /dev/null -X POST $B/webdados-mcp-connector
curl -s $B/.well-known/oauth-authorization-server/oauth/webdados-mcp-connector | jget "['client_id_metadata_document_supported']" | grep -q True && ok "client_id_metadata_document_supported" || fail "not advertised"

echo "2. Claude's and ChatGPT's real documents, signed in"
VER=$(head -c 48 /dev/urandom | base64 | tr '+/' '-_' | tr -d '=\n' | cut -c1-64)
CH=$(printf '%s' "$VER" | openssl dgst -binary -sha256 | base64 | tr '+/' '-_' | tr -d '=\n')
authq() { echo "response_type=code&client_id=$(enc "$1")&redirect_uri=$(enc "$2")&code_challenge=$CH&code_challenge_method=S256&state=s1&scope=read&resource=$(enc $B/webdados-mcp-connector)"; }
csrf=$(curl -s -c $J -b $J $B/login | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -c $J -b $J -o /dev/null -X POST $B/login --data-urlencode "_token=$csrf" --data-urlencode "email=$FREESCOUT_SANDBOX_AGENT_EMAIL" --data-urlencode "password=$FREESCOUT_SANDBOX_AGENT_PASSWORD"
# signin <client_id> <redirect_uri> <app name> <publisher host>: consent, code, token, a call, refresh.
signin() {
local CLIENT=$1 CB=$2 NAME=$3 HOST=$4
page=$(curl -s -c $J -b $J "$B/oauth/webdados-mcp-connector/authorize?$(authq $CLIENT $CB)")
echo "$page" | grep -q "Connect $NAME to FreeScout" && echo "$page" | grep -q "App published by:.*$HOST" && ok "$NAME: consent, published by $HOST" || fail "$NAME consent page: $(echo "$page" | grep -o 'alert-[a-z]*">[^<]*' | head -2)"
[ "$(q "select timestampdiff(second, now(), metadata_expires_at) between 250 and 300 from webdadosmcpconnector_oauth_clients where client_id='$CLIENT'")" = 1 ] && ok "$NAME: kept for the document's max-age (300 s)" || fail "$NAME: cache time"
csrf=$(echo "$page" | grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
loc=$(curl -s -c $J -b $J -o /dev/null -w '%{redirect_url}' -X POST $B/oauth/webdados-mcp-connector/authorize --data-urlencode "_token=$csrf" --data-urlencode "response_type=code" --data-urlencode "client_id=$CLIENT" --data-urlencode "redirect_uri=$CB" --data-urlencode "code_challenge=$CH" --data-urlencode "code_challenge_method=S256" --data-urlencode "state=s1" --data-urlencode "scope=read" --data-urlencode "resource=$B/webdados-mcp-connector" --data-urlencode "decision=allow")
CODE=$(python3 -c "import urllib.parse as u,sys;print(u.parse_qs(u.urlparse(sys.argv[1]).query).get('code',[''])[0])" "$loc")
[[ "$loc" == "$CB?"* ]] && [ -n "$CODE" ] && ok "$NAME: code sent to its callback" || fail "$NAME allow: $loc"
t=$(curl -s -X POST $B/oauth/webdados-mcp-connector/token -d grant_type=authorization_code -d code=$CODE --data-urlencode client_id=$CLIENT --data-urlencode redirect_uri=$CB -d code_verifier=$VER)
AT=$(echo "$t" | jget "['access_token']" 2>/dev/null); RT=$(echo "$t" | jget "['refresh_token']" 2>/dev/null)
[ -n "$AT" ] && ok "$NAME: token, as a public client with PKCE" || fail "$NAME token: $t"
curl -s -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $AT" -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami","arguments":{}}}' | grep -q "$FREESCOUT_SANDBOX_AGENT_EMAIL" && ok "$NAME: MCP call as the agent" || fail "$NAME: MCP call"
curl -s -X POST $B/oauth/webdados-mcp-connector/token -d grant_type=refresh_token -d refresh_token=$RT --data-urlencode client_id=$CLIENT | grep -q access_token && ok "$NAME: refresh" || fail "$NAME: refresh"
}
signin $CLAUDE $CB Claude claude.ai
# ChatGPT's document prefers private_key_jwt but also lists "none" in token_endpoint_auth_methods_supported.
signin $CHATGPT $CHATGPT_CB ChatGPT chatgpt.com

echo "3. refused"
refused() { curl -s -c $J -b $J "$B/oauth/webdados-mcp-connector/authorize?$(authq "$1" "$2")" | grep -q "$3" && ok "$4" || fail "$4: $(curl -s -c $J -b $J "$B/oauth/webdados-mcp-connector/authorize?$(authq "$1" "$2")" | grep -o 'alert[^<]*<[^<]*' | head -2)"; }
refused $CLAUDE https://evil.example/cb "redirect address does not match" "redirect not in the document"
refused ${FAKE}wrong-id https://example.com/cb "its client_id is not its own address" "document for another client_id"
refused ${FAKE}secret https://example.com/cb "only public apps" "app with a secret"
refused ${FAKE}no-public https://example.com/cb "only public apps" "app without public authentication"
refused ${FAKE}http-cb http://example.com/cb "must be https" "http redirect"
refused https://example.com https://example.com/cb "not a valid metadata document address" "no path"
refused "https://example.com/a/../b" https://example.com/cb "not a valid metadata document address" "dot segments"
refused https://127.0.0.1/doc https://example.com/cb "address not allowed" "local address"
refused https://github.com/freescout-help-desk/freescout/raw/dist/README.md https://example.com/cb "HTTP 30" "redirects not followed"
refused https://raw.githubusercontent.com/freescout-help-desk/freescout/dist/README.md https://example.com/cb "larger than 5120 bytes" "documents over 5 KB"
page=$(curl -s -c $J -b $J "$B/oauth/webdados-mcp-connector/authorize?$(authq ${FAKE}ok https://example.com/cb)")
echo "$page" | grep -q "Connect Test app to FreeScout" && ok "HTML stripped from the name" || fail "name"
page=$(curl -s -c $J -b $J "$B/oauth/webdados-mcp-connector/authorize?$(authq ${FAKE}chatgpt https://example.com/cb)")
echo "$page" | grep -q "Connect example.com to FreeScout" && ok "ChatGPT-style metadata accepts public authentication" || fail "ChatGPT-style metadata"

echo "4. registration still works"
curl -s -X POST $B/oauth/webdados-mcp-connector/register -H 'Content-Type: application/json' -d '{"client_name":"DCR","redirect_uris":["https://example.com/cb"]}' | grep -q wmcpc_ && ok "dynamic registration" || fail "DCR"

php_app "\Option::remove('mcptesthooks.cimd');"
echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
