#!/usr/bin/env bash
# Connections: the list of everyone's apps and tokens in Manage > Settings, a password change
# ending a user's connections, and get_conversation read in pages. Uses a throwaway user, so the
# sandbox's own tokens are never touched. Reseeds the sandbox.
set -u
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; B=$FREESCOUT_SANDBOX_URL; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
JA=$(mktemp); trap 'rm -f $JA' EXIT
csrf() { grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
login() { local t; t=$(curl -s -c $1 -b $1 $B/login | csrf); curl -s -c $1 -b $1 -o /dev/null -X POST $B/login --data-urlencode "_token=$t" --data-urlencode "email=$2" --data-urlencode "password=$3"; }
whoami() { curl -s -o /dev/null -w '%{http_code}' -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $1" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami","arguments":{}}}'; }
php $D/seed.php $APP --reset > /dev/null

EMAIL=conntest@sandbox.test
cleanup_user() { local id; id=$(q "select id from users where email='$EMAIL'"); [ -n "$id" ] && q "delete from webdadosmcpconnector_tokens where user_id=$id; delete from webdadosmcpconnector_oauth_refresh_tokens where user_id=$id; delete from users where id=$id"; true; }
cleanup_user
U=$(php_app "\$u = new App\User(); \$u->first_name = 'Connection'; \$u->last_name = 'Test'; \$u->email = '$EMAIL'; \$u->password = Hash::make('first-Pass-1'); \$u->role = App\User::ROLE_USER; \$u->status = App\User::STATUS_ACTIVE; \$u->save(); echo \$u->id;")
new_token() { (cd "$APP" && php artisan webdadosmcpconnector:create-token $EMAIL --name="$1") | grep -o 'wmcp_[A-Za-z0-9_-]*' | head -1; }
new_app() { php_app "\$r = new Modules\WebdadosMcpConnector\Entities\RefreshToken(); \$r->token_hash = hash('sha256', random_bytes(16)); \$r->family = '$1'; \$r->client_id = 'conntest-client'; \$r->user_id = $U; \$r->scopes = 'read write'; \$r->expires_at = now()->addDays(10); \$r->save();"; }
live_tokens() { q "select count(*) from webdadosmcpconnector_tokens where user_id=$U and revoked_at is null"; }
live_apps() { q "select count(*) from webdadosmcpconnector_oauth_refresh_tokens where user_id=$U and revoked_at is null"; }
login $JA $FREESCOUT_SANDBOX_ADMIN_EMAIL $FREESCOUT_SANDBOX_ADMIN_PASSWORD

echo "1. Connections list in the settings section"
TOK=$(new_token "Conntest laptop"); new_app conntestfamily1
p=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector)
echo "$p" | grep -q "Connection Test" && echo "$p" | grep -q "Conntest laptop" && echo "$p" | grep -q "conntestfamily1" && ok "lists the user's token and app" || fail "list: $(echo "$p" | grep -c Conntest)"
[ -n "$(php_app "echo Modules\WebdadosMcpConnector\Support\SettingsHooks::connectedApps(App\User::find($U))[0]['last_used'];")" ] && ok "an app whose access tokens are gone shows its last renewal, not Never" || fail "last used empty"
TID=$(q "select id from webdadosmcpconnector_tokens where user_id=$U and name='Conntest laptop'")
t=$(echo "$p" | csrf)
loc=$(curl -s -b $JA -c $JA -o /dev/null -w '%{redirect_url}' -X POST $B/users/$U/webdados-mcp-connector --data-urlencode "_token=$t" --data-urlencode "action=revoke_token" --data-urlencode "token_id=$TID" --data-urlencode "back=settings")
[[ "$loc" == */app-settings/webdadosmcpconnector ]] && [ "$(whoami $TOK)" = 401 ] && ok "admin revokes a token from the list, back to the settings page" || fail "revoke: '$loc' $(whoami $TOK)"
t=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector | csrf)
curl -s -b $JA -c $JA -o /dev/null -X POST $B/users/$U/webdados-mcp-connector --data-urlencode "_token=$t" --data-urlencode "action=disconnect" --data-urlencode "family=conntestfamily1" --data-urlencode "back=settings"
[ "$(live_apps)" = 0 ] && ok "admin disconnects an app from the list" || fail "app still live"
curl -s -b $JA $B/app-settings/webdadosmcpconnector | grep -q "Conntest laptop" && fail "revoked token still listed" || ok "revoked ones are no longer listed"

echo "2. A password change ends every connection"
TOK=$(new_token "Conntest second"); new_app conntestfamily2
[ "$(whoami $TOK)" = 200 ] && ok "token works" || fail "token does not work"
php_app "\$u = App\User::find($U); \$u->first_name = 'Connection2'; \$u->save();"
[ "$(whoami $TOK)" = 200 ] && [ "$(live_apps)" = 1 ] && ok "other profile changes keep the connections" || fail "revoked by a name change"
php_app "\$u = App\User::find($U); \$u->password = Hash::make('second-Pass-2'); \$u->save();"
[ "$(whoami $TOK)" = 401 ] && [ "$(live_tokens)" = 0 ] && [ "$(live_apps)" = 0 ] && ok "new password: token revoked and app disconnected" || fail "after password change: $(whoami $TOK) tokens $(live_tokens) apps $(live_apps)"
[ "$(whoami "$FREESCOUT_SANDBOX_AGENT_TOKEN")" = 200 ] && ok "other users' tokens untouched" || fail "another user's token stopped working"
cleanup_user

echo "3. get_conversation in pages"
C=$(q "select id from conversations where subject='Invoice needs a VAT number'")
r=$($T agent get_conversation "{\"id\":$C,\"max_threads\":3,\"include_events\":false}")
echo "$r" | python3 -c 'import json,sys; d=json.load(sys.stdin); assert len(d["threads"])==3 and d["threads_omitted"]==1 and d["page"]==1 and d["next_page"]==2' && ok "page 1: the 3 newest, 1 older left out, next_page 2" || fail "$r"
newest=$(echo "$r" | python3 -c 'import json,sys; print(json.load(sys.stdin)["threads"][0]["id"])')
r=$($T agent get_conversation "{\"id\":$C,\"max_threads\":3,\"include_events\":false,\"page\":2}")
echo "$r" | python3 -c 'import json,sys; d=json.load(sys.stdin); assert len(d["threads"])==1 and d["threads_omitted"]==0 and d["next_page"] is None and d["threads"][0]["id"]!='$newest && ok "page 2: the oldest one, no next page" || fail "$r"
r=$($T agent get_conversation "{\"id\":$C,\"max_threads\":3,\"include_events\":false,\"page\":3}")
echo "$r" | python3 -c 'import json,sys; d=json.load(sys.stdin); assert d["threads"]==[] and d["next_page"] is None' && ok "past the last page: empty" || fail "$r"

[ "$FAILED" = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
