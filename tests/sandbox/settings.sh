#!/usr/bin/env bash
# The settings section (Manage > Settings > MCP Connector) and the profile page, driven as a
# browser: login, forms with CSRF tokens, the access rules between users.
set -u
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; B=$FREESCOUT_SANDBOX_URL
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
JA=$(mktemp); JG=$(mktemp); trap 'rm -f $JA $JG' EXIT
csrf() { grep -o 'name="_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
login() { local t; t=$(curl -s -c $1 -b $1 $B/login | csrf); curl -s -c $1 -b $1 -o /dev/null -X POST $B/login --data-urlencode "_token=$t" --data-urlencode "email=$2" --data-urlencode "password=$3"; }
login $JA $FREESCOUT_SANDBOX_ADMIN_EMAIL $FREESCOUT_SANDBOX_ADMIN_PASSWORD; login $JG $FREESCOUT_SANDBOX_AGENT_EMAIL $FREESCOUT_SANDBOX_AGENT_PASSWORD
ADMIN=$(q "select id from users where email='$FREESCOUT_SANDBOX_ADMIN_EMAIL'"); AGENT=$(q "select id from users where email='$FREESCOUT_SANDBOX_AGENT_EMAIL'")
setting() { php_app "echo (int) Modules\WebdadosMcpConnector\Support\Settings::get('$1');"; }

echo "1. settings section"
p=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector)
echo "$p" | grep -q "$B/webdados-mcp-connector" && echo "$p" | grep -q 'id="mcp_writes"' && ok "renders with the connector URL and switches" || fail "settings page"
echo "$p" | grep -q 'id="mcp_order_addresses"' && echo "$p" | grep -q "personal data (PII) to the AI assistant of every person who connects" && ok "customer addresses switch, with the PII warning" || fail "addresses switch or warning missing"
[ "$(setting order_addresses)" = 0 ] && ok "customer addresses off by default" || fail "customer addresses on by default"
t=$(echo "$p" | csrf)
curl -s -b $JA -c $JA -o /dev/null -X POST $B/app-settings/webdadosmcpconnector --data-urlencode "_token=$t" --data-urlencode "settings[webdadosmcpconnector.enabled]=1" --data-urlencode "settings[webdadosmcpconnector.allowed_origins]=https://claude.ai"
[ "$(setting writes_enabled)" = 0 ] && [ "$(setting enabled)" = 1 ] && ok "unticked writes saved as off, enabled kept on" || fail "writes $(setting writes_enabled) enabled $(setting enabled)"
t=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector | csrf)
curl -s -b $JA -c $JA -o /dev/null -X POST $B/app-settings/webdadosmcpconnector --data-urlencode "_token=$t" --data-urlencode "settings[webdadosmcpconnector.enabled]=1" --data-urlencode "settings[webdadosmcpconnector.writes_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.sending_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.allowed_origins]=https://claude.ai
https://claude.com"
[ "$(setting writes_enabled)" = 1 ] && ok "writes switched back on" || fail "writes not on"
t=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector | csrf)
curl -s -b $JA -c $JA -o /dev/null -X POST $B/app-settings/webdadosmcpconnector --data-urlencode "_token=$t" --data-urlencode "settings[webdadosmcpconnector.enabled]=1" --data-urlencode "settings[webdadosmcpconnector.writes_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.sending_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.order_addresses]=1" --data-urlencode "settings[webdadosmcpconnector.allowed_origins]=https://claude.ai"
[ "$(setting order_addresses)" = 1 ] && ok "customer addresses switched on" || fail "customer addresses not saved"
t=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector | csrf)
curl -s -b $JA -c $JA -o /dev/null -X POST $B/app-settings/webdadosmcpconnector --data-urlencode "_token=$t" --data-urlencode "settings[webdadosmcpconnector.enabled]=1" --data-urlencode "settings[webdadosmcpconnector.writes_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.sending_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.allowed_origins]=https://claude.ai
https://claude.com"
[ "$(setting order_addresses)" = 0 ] && ok "customer addresses unticked: off again" || fail "customer addresses still on"
echo "$p" | grep -q 'id="mcp_sending"' && ok "sending switch on the page" || fail "sending switch missing"
php_app "\\Option::set('webdadosmcpconnector.sending_enabled', true);"
[ "$(setting sending_enabled)" = 1 ] && ok "sending on by default for installs that allowed changes" || fail "sending off"
t=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector | csrf)
curl -s -b $JA -c $JA -o /dev/null -X POST $B/app-settings/webdadosmcpconnector --data-urlencode "_token=$t" --data-urlencode "settings[webdadosmcpconnector.enabled]=1" --data-urlencode "settings[webdadosmcpconnector.writes_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.allowed_origins]=https://claude.ai"
[ "$(setting sending_enabled)" = 0 ] && ok "sending unticked: saved as off" || fail "sending still on"
curl -s -b $JA -c $JA -o /dev/null -X POST $B/app-settings/webdadosmcpconnector --data-urlencode "_token=$t" --data-urlencode "settings[webdadosmcpconnector.enabled]=1" --data-urlencode "settings[webdadosmcpconnector.writes_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.sending_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.allowed_origins]=https://claude.ai"
[ "$(setting sending_enabled)" = 1 ] && ok "sending switched back on" || fail "sending not on"
code=$(curl -s -b $JG -o /dev/null -w '%{http_code}' $B/app-settings/webdadosmcpconnector); [ "$code" != 200 ] && ok "agent cannot open the settings section ($code)" || fail "agent opened settings"

echo "1b. customer addresses switch only with the WooCommerce module"
php_app "\\App\\Module::setActive('woocommerce', false); \\Option::set('webdadosmcpconnector.order_addresses', true);"
p=$(curl -s -b $JA $B/app-settings/webdadosmcpconnector)
echo "$p" | grep -q 'id="mcp_order_addresses"' && fail "switch shown without the module" || ok "switch hidden without the WooCommerce module"
t=$(echo "$p" | csrf)
curl -s -b $JA -c $JA -o /dev/null -X POST $B/app-settings/webdadosmcpconnector --data-urlencode "_token=$t" --data-urlencode "settings[webdadosmcpconnector.enabled]=1" --data-urlencode "settings[webdadosmcpconnector.writes_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.sending_enabled]=1" --data-urlencode "settings[webdadosmcpconnector.allowed_origins]=https://claude.ai
https://claude.com"
[ "$(setting order_addresses)" = 1 ] && ok "saving the page then leaves the stored value alone" || fail "hidden setting reset by saving"
php_app "\\App\\Module::setActive('woocommerce', true); \\Option::set('webdadosmcpconnector.order_addresses', false);"
curl -s -b $JA $B/app-settings/webdadosmcpconnector | grep -q 'id="mcp_order_addresses"' && ok "shown again with the module active" || fail "switch not back"

echo "1c. server instructions name only the connection's tools"
init() { curl -s -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $1" -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}'; }
r=$(init $FREESCOUT_SANDBOX_AGENT_TOKEN)
echo "$r" | grep -qE "send_reply|delete_conversation|save_new_conversation_draft|send_new_conversation" && fail "read-only connection told about write tools: $(echo "$r" | grep -oE '(send_reply|delete_conversation|save_new_conversation_draft)' | head -3 | tr '\n' ' ')" || ok "read only: no sending, new conversation or delete lines"
r=$(init $FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN)
echo "$r" | grep -q "delete_conversation" && echo "$r" | grep -q "save_new_conversation_draft" && ! echo "$r" | grep -qE "send_reply|send_new_conversation" && ok "changes: delete and new-conversation drafts, nothing on sending" || fail "write connection instructions"
r=$(init $FREESCOUT_SANDBOX_AGENT_SEND_TOKEN)
echo "$r" | grep -q "send_reply" && echo "$r" | grep -q "send_new_conversation when the user asked to send" && echo "$r" | grep -q "delete_conversation" && ok "sending: every line" || fail "send connection instructions"

echo "2. profile page and personal tokens"
p=$(curl -s -b $JG $B/users/$AGENT/webdados-mcp-connector)
echo "$p" | grep -q "Connect an AI assistant" && echo "$p" | grep -q "MCP Connector" && ok "agent's own page" || fail "own page"
t=$(echo "$p" | csrf)
curl -s -b $JG -c $JG -o /dev/null -X POST $B/users/$AGENT/webdados-mcp-connector --data-urlencode "_token=$t" --data-urlencode "action=create_token" --data-urlencode "name=Settings test" --data-urlencode "days=30" --data-urlencode "write=1"
p=$(curl -s -b $JG -c $JG $B/users/$AGENT/webdados-mcp-connector)
TOK=$(echo "$p" | grep -o 'wmcp_[0-9a-f]\{16\}_[A-Za-z0-9_-]*' | head -1)
[ -n "$TOK" ] && ok "token shown once after creating it" || fail "no token shown"
curl -s -b $JG $B/users/$AGENT/webdados-mcp-connector | grep -q "$TOK" && fail "token shown again" || ok "not shown on the next load"
r=$(curl -s -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $TOK" -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"whoami","arguments":{}}}')
echo "$r" | grep -q '"write"' && echo "$r" | grep -q "$FREESCOUT_SANDBOX_AGENT_EMAIL" && ok "token works, with write" || fail "$r"
TID=$(q "select id from webdadosmcpconnector_tokens where name='Settings test' and revoked_at is null")
code=$(curl -s -b $JA -o /dev/null -w '%{http_code}' -X POST $B/users/$AGENT/webdados-mcp-connector --data-urlencode "_token=$(curl -s -b $JA $B/users/$AGENT/webdados-mcp-connector | csrf)" --data-urlencode "action=create_token" --data-urlencode "name=admin for agent")
[ "$code" = 403 ] && ok "admin cannot create a token for someone else" || fail "admin created a token ($code)"
code=$(curl -s -b $JG -o /dev/null -w '%{http_code}' $B/users/$ADMIN/webdados-mcp-connector); [ "$code" = 403 ] && ok "agent cannot open the admin's page" || fail "agent opened admin page ($code)"
t=$(curl -s -b $JG $B/users/$AGENT/webdados-mcp-connector | csrf)
curl -s -b $JG -o /dev/null -X POST $B/users/$AGENT/webdados-mcp-connector --data-urlencode "_token=$t" --data-urlencode "action=revoke_token" --data-urlencode "token_id=$TID"
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST $B/webdados-mcp-connector -H "Authorization: Bearer $TOK" -d '{"jsonrpc":"2.0","id":1,"method":"ping"}'); [ "$code" = 401 ] && ok "revoked token refused" || fail "revoked token gave $code"

echo "3. connected apps"
FAM=$(php_app "\$f = bin2hex(random_bytes(16)); \$c = new Modules\WebdadosMcpConnector\Entities\OAuthClient(); \$c->client_id = 'wmcpc_settingstest'.substr(\$f,0,8); \$c->name = 'Settings test app'; \$c->redirect_uris = json_encode(['https://claude.ai/api/mcp/auth_callback']); \$c->save();
\$r = new Modules\WebdadosMcpConnector\Entities\RefreshToken(); \$r->token_hash = hash('sha256', \$f); \$r->family = \$f; \$r->client_id = \$c->client_id; \$r->user_id = $AGENT; \$r->scopes = 'read write'; \$r->expires_at = now()->addDays(60); \$r->save();
list(\$t) = Modules\WebdadosMcpConnector\Auth\Tokens::create($AGENT, 'oauth', 'Settings test app', ['read'], now()->addHour(), \$c->client_id); \$t->family = \$f; \$t->save(); echo \$f;")
p=$(curl -s -b $JA $B/users/$AGENT/webdados-mcp-connector)
echo "$p" | grep -q "Settings test app" && echo "$p" | grep -q "claude.ai" && ok "admin sees the agent's app, with its host" || fail "app not listed"
curl -s -b $JA -o /dev/null -X POST $B/users/$AGENT/webdados-mcp-connector --data-urlencode "_token=$(echo "$p" | csrf)" --data-urlencode "action=disconnect" --data-urlencode "family=$FAM"
[ "$(q "select count(*) from webdadosmcpconnector_oauth_refresh_tokens where family='$FAM' and revoked_at is null")$(q "select count(*) from webdadosmcpconnector_tokens where family='$FAM' and revoked_at is null")" = 00 ] && ok "admin disconnected it: all its tokens revoked" || fail "still active"
curl -s -b $JG $B/users/$AGENT/webdados-mcp-connector | grep -q "Settings test app" && fail "still listed" || ok "no longer listed"
q "delete from webdadosmcpconnector_oauth_clients where name='Settings test app'"

echo "4. menu link"
curl -s -b $JG $B/users/profile/$AGENT | grep -q "/users/$AGENT/webdados-mcp-connector" && ok "profile menu links to the page" || fail "no menu link"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
