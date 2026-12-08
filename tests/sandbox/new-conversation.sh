#!/usr/bin/env bash
# New conversations: save_new_conversation_draft and send_new_conversation, their gates (admin
# switch, write and send scopes, confirm_send), mailbox access, input checks, the editor's
# defaults, repeats, sending a saved draft as it is, Send Later, and Better Mailbox Archive
# (archived mailbox, sending switch). The sandbox queues to its database with no worker, so
# nothing leaves: a queued App\Jobs\SendReplyToCustomer job is the proof that FreeScout would send.
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
set_opt() { php_app "\Option::set('webdadosmcpconnector.$1', $2);"; }
tools() { curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $1" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'; }
jobs() { q "select count(*) from jobs where payload like '%SendReplyToCustomer%'"; }
field() { python3 -c "import json,sys; d=json.load(sys.stdin); print(d.get('$1') if d.get('$1') is not None else '')"; }
php $D/seed.php $APP --reset > /dev/null
AGENT=$(q "select id from users where email='$FREESCOUT_SANDBOX_AGENT_EMAIL'")
SUPPORT=$(q "select id from mailboxes where email='support@sandbox.test'"); SALES=$(q "select id from mailboxes where email='sales@sandbox.test'")
php_app "\Option::set('bettermailboxarchive.send_enabled_mailbox_$SUPPORT', '1');"
set_opt writes_enabled false

echo "1. gates"
tools $FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN | grep -q '"save_new_conversation_draft"' && fail "offered with changes off" || ok "not offered while the admin switch is off"
set_opt writes_enabled true
tools $FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN | grep -q '"save_new_conversation_draft"' && ok "draft tool offered with the write scope" || fail "draft tool not offered"
tools $FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN | grep -q '"send_new_conversation"' && fail "send tool offered without the send scope" || ok "send tool needs the send scope"
tools $FREESCOUT_SANDBOX_AGENT_SEND_TOKEN | grep -q '"send_new_conversation"' && ok "send tool offered with the send scope" || fail "send tool not offered"
tools $FREESCOUT_SANDBOX_AGENT_TOKEN | grep -q '"save_new_conversation_draft"' && fail "offered to a read-only token" || ok "not offered to a read-only token"

echo "2. input checks and access"
r=$($T agentw save_new_conversation_draft '{"to":"rita@example.com","subject":"Hello","text":"Hi"}'); echo "$r" | grep -q 'mailbox_id' && ok "mailbox_id required" || fail "$r"
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SALES,\"to\":\"rita@example.com\",\"subject\":\"Hello\",\"text\":\"Hi\"}"); echo "$r" | grep -q 'no access' && ok "mailbox without access refused" || fail "$r"
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"rita@example.com, joao@example.com\",\"subject\":\"Hello\",\"text\":\"Hi\"}"); echo "$r" | grep -q 'one valid email' && ok "only one recipient" || fail "$r"
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"not-an-email\",\"subject\":\"Hello\",\"text\":\"Hi\"}"); echo "$r" | grep -q 'one valid email' && ok "invalid address refused" || fail "$r"
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"rita@example.com\",\"subject\":\" \",\"text\":\"Hi\"}"); echo "$r" | grep -q 'subject is empty' && ok "empty subject refused" || fail "$r"
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"rita@example.com\",\"subject\":\"Hello\",\"text\":\"Hi\",\"cc\":[\"bad\"]}"); echo "$r" | grep -q 'invalid email' && ok "invalid CC refused" || fail "$r"

echo "3. save_new_conversation_draft"
j0=$(jobs)
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"Rita.Gomes@example.com\",\"cc\":[\"ana.lima@example.com\"],\"subject\":\"Your license renewal\",\"text\":\"Hi Rita,\n\nYour license can no longer be renewed.\"}")
ND=$(echo "$r" | field id); NDT=$(echo "$r" | field draft_id)
[ -n "$ND" ] && [ "$(q "select concat(state,'/',created_by_user_id,'/',subject) from conversations where id=$ND")" = "1/$AGENT/Your license renewal" ] && ok "draft conversation created by the agent" || fail "$r"
[ "$(q "select concat(state,'/',type,'/',\`to\`,'/',cc) from threads where id=$NDT")" = "1/2/[\"rita.gomes@example.com\"]/[\"ana.lima@example.com\"]" ] && ok "draft thread: to and CC saved" || fail "thread: $(q "select concat(state,'/',type,'/',ifnull(\`to\`,''),'/',ifnull(cc,'')) from threads where id=$NDT")"
[ "$(q "select count(*) from conversation_folder cf join folders f on f.id=cf.folder_id where cf.conversation_id=$ND and f.type=30")" = 1 ] && ok "in the Drafts folder" || fail "not in Drafts"
[ "$(jobs)" = "$j0" ] && ok "nothing queued" || fail "a draft queued an email"
r=$($T agentw save_new_conversation_draft "{\"id\":$ND,\"to\":\"rita.gomes@example.com\",\"cc\":[\"ana.lima@example.com\"],\"subject\":\"Your license renewal\",\"text\":\"Hi Rita,\n\nYour subscription was cancelled, so it can no longer be renewed.\"}")
[ "$(echo "$r" | field draft_id)" = "$NDT" ] && q "select body from threads where id=$NDT" | grep -q "subscription was cancelled" && [ "$(q "select count(*) from conversations where subject='Your license renewal'")" = 1 ] && ok "updated in place, no second draft" || fail "$r"
r=$($T agentw save_new_conversation_draft "{\"id\":$ND,\"mailbox_id\":$SALES,\"to\":\"rita.gomes@example.com\",\"subject\":\"x\",\"text\":\"x\"}"); echo "$r" | grep -q 'another mailbox' && ok "cannot move a draft to another mailbox" || fail "$r"
C=$(q "select id from conversations where subject='Order 1234 arrived damaged'")
r=$($T agentw save_new_conversation_draft "{\"id\":$C,\"to\":\"x@example.com\",\"subject\":\"x\",\"text\":\"x\"}"); echo "$r" | grep -q 'Not one of your unsent new-conversation drafts' && ok "an existing conversation is not a new-conversation draft" || fail "$r"
r=$($T agentw save_draft "{\"id\":$ND,\"text\":\"x\"}"); echo "$r" | grep -q 'save_new_conversation_draft' && ok "save_draft points to the new tool" || fail "$r"

echo "4. send_new_conversation"
j0=$(jobs)
r=$($T agents send_new_conversation "{\"mailbox_id\":$SUPPORT,\"to\":\"joao.reis@example.com\",\"subject\":\"Your new license\",\"text\":\"Hi Joao,\n\nHere is your new license.\"}"); echo "$r" | grep -q 'confirm_send' && [ "$(jobs)" = "$j0" ] && ok "refused without confirm_send" || fail "$r"
r=$($T agents send_new_conversation "{\"mailbox_id\":$SUPPORT,\"to\":\"joao.reis@example.com\",\"subject\":\"Your new license\",\"text\":\"Hi Joao,\n\nHere is your new license.\",\"confirm_send\":true}")
NC=$(echo "$r" | field id); NT=$(echo "$r" | field thread_id)
[ -n "$NC" ] && [ -n "$NT" ] && [ "$(jobs)" -gt "$j0" ] && ok "sent: conversation created and queued for delivery" || fail "$r"
[ "$(q "select concat(state,'/',mailbox_id,'/',customer_email,'/',created_by_user_id) from conversations where id=$NC")" = "2/$SUPPORT/joao.reis@example.com/$AGENT" ] && ok "published, in Support, to the customer, by the agent" || fail "conversation: $(q "select concat(state,'/',mailbox_id,'/',ifnull(customer_email,''),'/',created_by_user_id) from conversations where id=$NC")"
[ "$(q "select concat(type,'/',state,'/',\`to\`) from threads where id=$NT")" = "2/2/[\"joao.reis@example.com\"]" ] && ok "thread: an agent message, published" || fail "thread: $(q "select concat(type,'/',state,'/',ifnull(\`to\`,'')) from threads where id=$NT")"
[ "$(q "select concat(status,'/',ifnull(user_id,'-')) from conversations where id=$NC")" = "2/$AGENT" ] && ok "mailbox defaults: pending, assigned to the sender" || fail "conversation: $(q "select concat(status,'/',ifnull(user_id,'-')) from conversations where id=$NC")"
[ "$(q "select count(*) from customers c join emails e on e.customer_id=c.id where e.email='joao.reis@example.com'")" = 1 ] && ok "customer created" || fail "no customer"
j1=$(jobs); r=$($T agents send_new_conversation "{\"mailbox_id\":$SUPPORT,\"to\":\"joao.reis@example.com\",\"subject\":\"Your new license\",\"text\":\"Hi Joao,\n\nHere is your new license.\",\"confirm_send\":true}")
echo "$r" | grep -q "repeated_call" && [ "$(jobs)" = "$j1" ] && ok "repeated call: first result back, not sent again" || fail "$r"
$T agents send_reply "{\"id\":999999,\"text\":\"x\",\"confirm_send\":true}" > /dev/null  # a refused call: the next one is not a repeat
r=$($T agents send_new_conversation "{\"mailbox_id\":$SUPPORT,\"to\":\"joao.reis@example.com\",\"subject\":\"Your new license\",\"text\":\"Hi Joao,\n\nHere is your new license.\",\"confirm_send\":true}")
echo "$r" | grep -q 'a few minutes ago' && [ "$(jobs)" = "$j1" ] && ok "same conversation again refused" || fail "$r"
r=$($T agents send_reply "{\"id\":$ND,\"text\":\"x\",\"confirm_send\":true}"); echo "$r" | grep -q 'send_new_conversation' && ok "send_reply points to the new tool" || fail "$r"

echo "5. send a saved draft as it is"
q "update threads set body='<p>Hi Rita,</p><p>Edited in FreeScout before sending.</p>' where id=$NDT"
r=$($T agents send_new_conversation "{\"id\":$ND,\"text\":\"x\",\"confirm_send\":true}"); echo "$r" | grep -q 'leave .*text.* out' && ok "id with other fields refused" || fail "$r"
j0=$(jobs); r=$($T agents send_new_conversation "{\"id\":$ND,\"confirm_send\":true}")
[ "$(echo "$r" | field id)" = "$ND" ] && [ "$(jobs)" -gt "$j0" ] && ok "draft sent" || fail "$r"
[ "$(q "select concat(c.state,'/',t.state,'/',c.customer_email,'/',t.cc) from conversations c join threads t on t.conversation_id=c.id where t.id=$NDT")" = "2/2/rita.gomes@example.com/[\"ana.lima@example.com\"]" ] && ok "published with its recipient and CC" || fail "$(q "select concat(c.state,'/',t.state,'/',ifnull(c.customer_email,''),'/',ifnull(t.cc,'')) from conversations c join threads t on t.conversation_id=c.id where t.id=$NDT")"
q "select body from threads where id=$NDT" | grep -q 'Edited in FreeScout' && ok "sent with the edit made in FreeScout" || fail "body changed"
j1=$(jobs); r=$($T agents send_new_conversation "{\"id\":$ND,\"confirm_send\":true}"); echo "$r" | grep -q "repeated_call" && [ "$(jobs)" = "$j1" ] && ok "repeated call: first result back, not sent again" || fail "$r"
$T agents send_reply "{\"id\":999999,\"text\":\"x\",\"confirm_send\":true}" > /dev/null  # a refused call: the next one is not a repeat
r=$($T agents send_new_conversation "{\"id\":$ND,\"confirm_send\":true}"); echo "$r" | grep -q 'Not one of your unsent' && ok "a sent draft cannot be sent again" || fail "$r"
OTHER=$($T adminw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"x@example.com\",\"subject\":\"Admin draft\",\"text\":\"x\"}" | field id)
r=$($T agents send_new_conversation "{\"id\":$OTHER,\"confirm_send\":true}"); echo "$r" | grep -qE 'no access|Not one of your' && ok "another user's draft refused" || fail "$r"

echo "6. Send Later"
if [ -d "$APP/Modules/SendLater" ]; then
  r=$($T agents send_new_conversation "{\"mailbox_id\":$SUPPORT,\"to\":\"marta.dias@example.com\",\"subject\":\"Later\",\"text\":\"Hi Marta\",\"send_at\":\"$(date -d '+1 day' '+%Y-%m-%d') 10:00\",\"confirm_send\":true}")
  SC=$(echo "$r" | field id); echo "$r" | grep -q 'Scheduled' && [ -n "$SC" ] && $T agent get_conversation "{\"id\":$SC}" | grep -q '"scheduled_for"' && ok "send_at: scheduled, shown as scheduled" || fail "$r"
else
  ok "Send Later not installed, skipped"
fi

echo "7. Better Mailbox Archive"
php_app "\Option::set('bettermailboxarchive.send_enabled_mailbox_$SUPPORT', '0');"
j0=$(jobs); r=$($T agents send_new_conversation "{\"mailbox_id\":$SUPPORT,\"to\":\"off@example.com\",\"subject\":\"Off\",\"text\":\"Should not go\",\"confirm_send\":true}")
echo "$r" | grep -q 'Sending is turned off' && [ "$(jobs)" = "$j0" ] && [ "$(q "select count(*) from conversations where subject='Off'")" = 0 ] && ok "sending off: refused, nothing created or queued" || fail "$r"
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"off@example.com\",\"subject\":\"Off draft\",\"text\":\"x\"}"); echo "$r" | grep -q '"ok": true' && ok "sending off: a draft can still be saved" || fail "$r"
php_app "\Option::set('bettermailboxarchive.send_enabled_mailbox_$SUPPORT', '1');"
php_app "\$m = App\Mailbox::find($SUPPORT); \$m->state = App\Mailbox::STATE_ARCHIVED; \$m->save();"
php_app "\Option::set('bettermailboxarchive.hidden_from_admins_mailbox_$SUPPORT', '0');"
r=$($T adminw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"arch@example.com\",\"subject\":\"Archived\",\"text\":\"x\"}"); echo "$r" | grep -q 'archived and read only' && ok "archived: draft refused" || fail "$r"
j0=$(jobs); r=$($T agents send_new_conversation "{\"mailbox_id\":$SUPPORT,\"to\":\"arch@example.com\",\"subject\":\"Archived\",\"text\":\"x\",\"confirm_send\":true}"); echo "$r" | grep -qE 'archived and read only|no access' && [ "$(jobs)" = "$j0" ] && ok "archived: send refused" || fail "$r"
[ "$(q "select count(*) from conversations where subject='Archived'")" = 0 ] && ok "archived: nothing created" || fail "conversation created in an archived mailbox"
php_app "\$m = App\Mailbox::find($SUPPORT); \$m->state = App\Mailbox::STATE_ACTIVE; \$m->save();"

echo "8. audit"
[ "$(q "select count(*) from webdadosmcpconnector_audit where tool='send_new_conversation' and success=1")" -ge 2 ] && ok "sends recorded" || fail "sends not audited"
[ "$(q "select count(*) from webdadosmcpconnector_audit where tool in ('send_new_conversation','save_new_conversation_draft') and success=0")" -ge 2 ] && ok "refusals recorded" || fail "refusals not audited"
[ "$(q "select count(*) from webdadosmcpconnector_audit where details like '%new license%' or message like '%new license%'")" = 0 ] && ok "no message text in the audit" || fail "text in audit"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
