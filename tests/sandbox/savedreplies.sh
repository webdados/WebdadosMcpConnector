#!/usr/bin/env bash
# list_saved_replies, get_saved_reply and reply_template with Saved Replies 1.0.68 (official module,
# copied from production into the sandbox and active). Reseeds the sandbox first.
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
tools() { source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_TOKEN" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'; }
php $D/seed.php $APP --reset > /dev/null
q "delete from saved_replies"
SUPPORT=$(q "select id from mailboxes where email='support@sandbox.test'"); SALES=$(q "select id from mailboxes where email='sales@sandbox.test'"); C=$(q "select id from conversations where subject='Order 1234 arrived damaged'")
ins() { q "insert into saved_replies (mailbox_id,name,text,user_id,sort_order,parent_saved_reply_id,global,auto_load,created_at,updated_at) values ($1,'$2','$3',1,$4,$5,$6,$7,now(),now()); select last_insert_id();"; }
R_OWN=$(ins $SUPPORT 'Damaged item' '<p>Hi {%customer.firstName%}, sorry about the damage.</p>' 1 0 0 0)
R_TPL=$(ins $SUPPORT 'Default greeting' '<p>Hello {%customer.firstName%},</p><p></p><p>Kind regards</p>' 2 0 0 1)
R_GLOB=$(ins $SALES 'Opening hours' '<p>We are open 9 to 6.</p>' 3 0 1 0)
R_CHILD=$(ins $SALES 'Weekend' '<p>Closed at weekends.</p>' 4 $R_GLOB 0 0)
R_PRIV=$(ins $SALES 'Internal pricing' '<p>Discount 30%.</p>' 5 0 0 0)
php_app "Cache::flush();"

echo "1. tools offered"
tools | grep -q list_saved_replies && ok "list_saved_replies and get_saved_reply listed" || fail "not listed"

echo "2. list for Support: own replies, plus global ones from Sales and their children"
r=$($T agent list_saved_replies "{\"mailbox_id\":$SUPPORT}")
names=$(echo "$r" | python3 -c "import json,sys; print(','.join(x['name'] for x in json.load(sys.stdin)['saved_replies']))")
[ "$names" = "Damaged item,Default greeting,Opening hours,Weekend" ] && ok "same set and order as the editor menu ($names)" || fail "got $names"
echo "$r" | python3 -c "import json,sys; d={x['name']:x for x in json.load(sys.stdin)['saved_replies']}; assert d['Default greeting']['default_template'] and d['Opening hours']['global'] and d['Weekend']['parent_id']" && ok "default_template, global and parent flags" || fail "flags"

echo "3. get_saved_reply"
$T agent get_saved_reply "{\"saved_reply_id\":$R_OWN,\"id\":$C}" | grep -q "Hi Ana, sorry about the damage" && ok "variables filled in for the conversation" || fail "variables"
$T agent get_saved_reply "{\"saved_reply_id\":$R_CHILD,\"id\":$C}" | grep -q "Closed at weekends" && ok "child of a global reply readable" || fail "child"
$T agent get_saved_reply "{\"saved_reply_id\":$R_PRIV,\"id\":$C}" | grep -q "not found in this mailbox" && ok "reply not offered in the mailbox refused" || fail "private reply readable"
$T agent list_saved_replies "{\"mailbox_id\":$SALES}" | grep -q "no access" && ok "no listing for a mailbox without access" || fail "Sales listed"
[ "$(q "select count(*) from attachments")" = 0 ] && ok "reading created no attachment rows" || fail "attachments created"

echo "4. reply_template in get_conversation"
r=$($T agent get_conversation "{\"id\":$C}")
echo "$r" | python3 -c "import json,sys; t=json.load(sys.stdin)['reply_template']; assert t['name']=='Default greeting' and 'Hello Ana,' in t['text'] and 'Kind regards' in t['text']" && ok "default template, filled in" || fail "$(echo "$r" | grep -o '"reply_template".\{0,200\}')"
$T agent search_conversations '{"per_page":1}' | grep -q reply_template && fail "in search" || ok "not added to search results"

tools_as() { source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer ${!1}" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'; }
tools_as FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN | grep -q "returns a reply_template" && ok "save_draft mentions reply_template" || fail "save_draft description"

echo "5. module inactive"
php_app "\App\Module::setActive('savedreplies', false);"
tools | grep -q list_saved_replies && fail "listed while inactive" || ok "tools not listed"
$T agent get_conversation "{\"id\":$C}" | grep -q reply_template && fail "template while inactive" || ok "no reply_template"
tools_as FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN | grep -q "returns a reply_template" && fail "save_draft mentions reply_template while inactive" || ok "save_draft does not mention reply_template"
php_app "\App\Module::setActive('savedreplies', true);"
q "delete from saved_replies"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
