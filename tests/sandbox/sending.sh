#!/usr/bin/env bash
# Sending: send_reply, send_draft, the gates (admin switch, send scope, confirm_send),
# the editor's defaults, repeats, Send Later (warning, scheduling, cancel, send now) and Better
# Mailbox Archive's sending switch. The sandbox queues to its database with no worker, so nothing
# leaves: a queued App\Jobs\SendReplyToCustomer job is the proof that FreeScout would send.
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
set_opt() { php_app "\Option::set('webdadosmcpconnector.$1', $2);"; }
tools() { curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_SEND_TOKEN" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'; }
jobs() { q "select count(*) from jobs where payload like '%SendReplyToCustomer%'"; }
php $D/seed.php $APP --reset > /dev/null
AGENT=$(q "select id from users where email='$FREESCOUT_SANDBOX_AGENT_EMAIL'"); SUPPORT=$(q "select id from mailboxes where email='support@sandbox.test'")
C=$(q "select id from conversations where subject='Order 1234 arrived damaged'"); C2=$(q "select id from conversations where subject='Invoice needs a VAT number'")
set_opt sending_enabled true
set_opt writes_enabled false
php_app "\Option::set('bettermailboxarchive.send_enabled_mailbox_$SUPPORT', '1');"

echo "1. gates"
tools | grep -q '"send_reply"' && fail "offered with changes and sending off" || ok "not offered while the admin switch is off"
set_opt writes_enabled true
tools | grep -q '"send_reply"' && tools | grep -q '"send_draft"' && ok "offered with the switch and the send scope" || fail "not offered"
$T agentw send_reply "{\"id\":$C,\"text\":\"x\",\"confirm_send\":true}" | grep -q "Unknown tool" && ok "not offered to a token without the send scope" || fail "write token can send"
set_opt sending_enabled false
tools | grep -q '"send_reply"' && fail "offered with the sending switch off" || ok "not offered while the sending switch is off, changes still on"
tools | grep -q '"save_draft"' && ok "drafts still offered with sending off" || fail "drafts lost with sending off"
$T agents send_reply "{\"id\":$C,\"text\":\"x\",\"confirm_send\":true}" | grep -q "Unknown tool" && ok "a token that has the send scope cannot send with the switch off" || fail "sent with the switch off"
set_opt sending_enabled true
tools | grep -q '"send_reply"' && ok "offered again with the switch back on" || fail "not offered after turning sending back on"

echo "2. send_reply"
j0=$(jobs); r=$($T agents send_reply "{\"id\":$C,\"text\":\"Hi Ana\"}")
echo "$r" | grep -q "confirm_send" && [ "$(jobs)" = "$j0" ] && ok "refused without confirm_send" || fail "$r"
r=$($T agents send_reply "{\"id\":$C,\"text\":\"Hi Ana, a replacement ships on Monday.\",\"confirm_send\":true}")
TH=$(echo "$r" | python3 -c "import json,sys; print(json.load(sys.stdin).get('thread_id') or '')")
[ -n "$TH" ] && [ "$(jobs)" -gt "$j0" ] && ok "sent: reply saved and queued for delivery" || fail "$r"
[ "$(q "select concat(type,'/',state,'/',created_by_user_id,'/',\`to\`,'/',cc) from threads where id=$TH")" = "2/2/$AGENT/[\"ana.silva@example.com\"]/[\"pedro.silva@example.com\"]" ] && ok "to the customer, CC kept, by the agent" || fail "thread: $(q "select concat(type,'/',state,'/',created_by_user_id,'/',\`to\`,'/',ifnull(cc,'')) from threads where id=$TH")"
[ "$(q "select concat(status,'/',ifnull(user_id,'-'),'/',cc) from conversations where id=$C")" = "2/$AGENT/[\"pedro.silva@example.com\"]" ] && ok "mailbox defaults: pending, assigned to the replier (was unassigned), conversation CC kept" || fail "conversation: $(q "select concat(status,'/',ifnull(user_id,'-'),'/',ifnull(cc,'')) from conversations where id=$C")"
j1=$(jobs); r=$($T agents send_reply "{\"id\":$C,\"text\":\"Hi Ana, a replacement ships on Monday.\",\"confirm_send\":true}"); echo "$r" | grep -q "repeated_call" && [ "$(jobs)" = "$j1" ] && ok "repeated call: first result back, not sent again" || fail "$r"
$T agents send_reply "{\"id\":999999,\"text\":\"x\",\"confirm_send\":true}" > /dev/null  # a refused call: the next one is not a repeat
r=$($T agents send_reply "{\"id\":$C,\"text\":\"Hi Ana, a replacement ships on Monday.\",\"confirm_send\":true}"); echo "$r" | grep -q "a few minutes ago" && [ "$(jobs)" = "$j1" ] && ok "same text again refused" || fail "$r"

echo "3. send_draft"
D1=$($T agentw save_draft "{\"id\":$C2,\"text\":\"Hi John, here is the corrected invoice.\"}" | python3 -c "import json,sys; print(json.load(sys.stdin)['draft_id'])")
q "update threads set body='<p>Hi John, here is the corrected invoice (edited in FreeScout).</p>' where id=$D1"
j0=$(jobs); r=$($T agents send_draft "{\"draft_id\":$D1,\"confirm_send\":true}")
[ "$(q "select concat(state,'/',body) from threads where id=$D1")" = "2/<p>Hi John, here is the corrected invoice (edited in FreeScout).</p>" ] && [ "$(jobs)" -gt "$j0" ] && ok "the draft itself was sent, with the edit made in FreeScout" || fail "$r"
j1=$(jobs); r=$($T agents send_draft "{\"draft_id\":$D1,\"confirm_send\":true}"); echo "$r" | grep -q "repeated_call" && [ "$(jobs)" = "$j1" ] && ok "repeated call: first result back, not sent again" || fail "$r"
$T agents send_reply "{\"id\":999999,\"text\":\"x\",\"confirm_send\":true}" > /dev/null  # a refused call: the next one is not a repeat
r=$($T agents send_draft "{\"draft_id\":$D1,\"confirm_send\":true}"); echo "$r" | grep -q "Not one of your unsent" && ok "a sent draft cannot be sent again" || fail "$r"

echo "4. Send Later"
php_app "\$t = App\Thread::find($TH); \$t->setMeta('sl.schedule', date('Y-m-d H:i:00', strtotime('+1 day'))); \$t->save(); \$c = \$t->conversation; \$c->scheduled = 1; \$c->save();"
r=$($T agents send_reply "{\"id\":$C,\"text\":\"Another update\",\"confirm_send\":true}")
echo "$r" | grep -q "already has a reply scheduled" && echo "$r" | grep -q "thread $TH" && ok "warned about the scheduled reply, nothing sent" || fail "$r"
r=$($T agents cancel_scheduled_reply "{\"thread_id\":$TH}")
[ "$(q "select state from threads where id=$TH")" = 1 ] && ok "cancel: back to a draft" || fail "$r"
r=$($T agents send_reply "{\"id\":$C,\"text\":\"Scheduled for tomorrow\",\"send_at\":\"$(date -d '+1 day' '+%Y-%m-%d') 10:00\",\"confirm_send\":true}")
TS=$(echo "$r" | python3 -c "import json,sys; print(json.load(sys.stdin).get('thread_id') or '')")
[ -n "$TS" ] && $T agent get_conversation "{\"id\":$C}" | grep -q '"scheduled_for"' && ok "send_at: scheduled, shown as scheduled" || fail "$r"
r=$($T agents send_reply "{\"id\":$C,\"text\":\"Go anyway\",\"confirm_send\":true,\"acknowledge_scheduled\":true}"); echo "$r" | grep -q '"ok": true' && ok "acknowledge_scheduled lets it through" || fail "$r"
TS2=$($T agents send_reply "{\"id\":$C2,\"text\":\"Later for John\",\"send_at\":\"$(date -d '+2 day' '+%Y-%m-%d') 09:00\",\"confirm_send\":true}" | python3 -c "import json,sys; print(json.load(sys.stdin).get('thread_id') or '')")
r=$($T agents send_scheduled_now "{\"thread_id\":$TS2,\"confirm_send\":true}")
[ -n "$TS2" ] && echo "$r" | grep -q '"ok": true' && ! $T agent get_conversation "{\"id\":$C2}" | grep -q '"scheduled_for"' && ok "send now: a scheduled reply released" || fail "send now: TS2=$TS2 $r"

echo "5. Better Mailbox Archive: sending switched off"
php_app "\Option::set('bettermailboxarchive.send_enabled_mailbox_$SUPPORT', '0');"
j0=$(jobs); r=$($T agents send_reply "{\"id\":$C2,\"text\":\"Should not go\",\"confirm_send\":true}")
echo "$r" | grep -qE "Sending is turned off|Replying is not available" && [ "$(jobs)" = "$j0" ] && ok "refused, nothing queued" || fail "$r"
php_app "\Option::set('bettermailboxarchive.send_enabled_mailbox_$SUPPORT', '1');"

echo "6. audit"
[ "$(q "select count(*) from webdadosmcpconnector_audit where tool in ('send_reply','send_draft') and success=1")" -ge 4 ] && ok "sends recorded" || fail "audit"
[ "$(q "select count(*) from webdadosmcpconnector_audit where details like '%replacement ships%'")" = 0 ] && ok "no message text in the audit" || fail "text in audit"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
