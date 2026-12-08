#!/usr/bin/env bash
# The connector with Send Later (official module, copied from production into the sandbox's
# Modules and active). Reseeds, then marks an agent reply as scheduled the way Send Later does
# (thread meta "sl.schedule", conversations.scheduled), and checks scheduled_for and
# has_scheduled_reply in get_conversation and search_conversations.
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
php $D/seed.php $APP --reset > /dev/null
C=$(q "select id from conversations where subject='Invoice needs a VAT number'"); TH=$(q "select id from threads where conversation_id=$C and type=2 limit 1")
schedule() { php_app "\$t = App\Thread::find($TH); \$t->setMeta('sl.schedule', date('Y-m-d H:i:00', strtotime('$1'))); \$t->save(); \$c = \$t->conversation; \$c->scheduled = $2; \$c->save();"; }
active() { php_app "\App\Module::setActive('sendlater', $1);"; }

echo "1. reply scheduled for tomorrow"
active true; schedule "+1 day" 1
r=$($T agent get_conversation "{\"id\":$C}")
echo "$r" | python3 -c "import json,sys; d=json.load(sys.stdin); t=[x for x in d['threads'] if x['id']==$TH][0]; assert 'scheduled_for' in t and d.get('has_scheduled_reply') is True" && ok "scheduled_for on the reply, has_scheduled_reply on the conversation" || fail "$(echo "$r" | head -c 400)"
$T agent search_conversations '{"query":"VAT"}' | grep -q '"has_scheduled_reply": true' && ok "has_scheduled_reply in search" || fail "search"
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_TOKEN" -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}' | grep -q 'scheduled_for' && ok "instructions mention it" || fail "instructions"

tools_as() { source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer ${!1}" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'; }
tools_as FREESCOUT_SANDBOX_AGENT_SEND_TOKEN | grep -q acknowledge_scheduled && ok "acknowledge_scheduled offered" || fail "acknowledge_scheduled missing"

echo "2. date passed"
schedule "-1 hour" 0
$T agent get_conversation "{\"id\":$C}" | grep -qE 'scheduled_for|has_scheduled_reply' && fail "still marked" || ok "not marked once the date has passed"

echo "3. Send Later inactive"
schedule "+1 day" 1; active false
$T agent get_conversation "{\"id\":$C}" | grep -qE 'scheduled_for|has_scheduled_reply' && fail "marked while inactive" || ok "results unchanged while inactive"
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_TOKEN" -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}' | grep -q 'scheduled_for' && fail "instructions while inactive" || ok "no instruction line while inactive"
tools_as FREESCOUT_SANDBOX_AGENT_SEND_TOKEN | grep -q acknowledge_scheduled && fail "acknowledge_scheduled while inactive" || ok "no acknowledge_scheduled while inactive"
active true; schedule "-1 hour" 0

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
