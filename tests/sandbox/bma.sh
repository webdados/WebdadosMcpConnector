#!/usr/bin/env bash
# The connector with Better Mailbox Archive (webdados/BetterMailboxArchive), linked into the
# sandbox's Modules and active. Reseeds the sandbox, archives Sales, and checks that the
# module's rules apply through the connector: hidden from administrators, archived read only,
# sending switch, sending_enabled in list_mailboxes.
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
bma() { php_app "\Option::set('bettermailboxarchive.$1_mailbox_$2', '$3');"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
php $D/seed.php $APP --reset > /dev/null
SUPPORT=$(q "select id from mailboxes where email='support@sandbox.test'"); SALES=$(q "select id from mailboxes where email='sales@sandbox.test'")
C=$(q "select id from conversations where subject='Order 1234 arrived damaged'"); CS=$(q "select id from conversations where subject='Bulk order quote for 200 frames'")
php_app "\$m = App\Mailbox::find($SALES); \$m->state = App\Mailbox::STATE_ARCHIVED; \$m->save();"
for s in hidden_from_admins; do bma $s $SALES 0; done; bma send_enabled $SUPPORT 1

echo "1. list_mailboxes"
r=$($T admin list_mailboxes)
echo "$r" | python3 -c "import json,sys; m={x['name']:x for x in json.load(sys.stdin)['mailboxes']}; assert m['Sales']['archived'] is True and m['Sales']['sending_enabled'] is False and m['Support']['sending_enabled'] is True" && ok "Sales archived and not sending, Support sending" || fail "$(echo "$r" | head -c 300)"

echo "2. hidden from administrators too"
bma hidden_from_admins $SALES 1
$T admin list_mailboxes | grep -q '"Sales"' && fail "Sales listed" || ok "not listed"
$T admin get_conversation "{\"id\":$CS}" | grep -q "no access" && ok "conversation not found" || fail "conversation readable"
$T admin search_conversations '{"query":"hotel"}' | grep -q '"total": 0' && ok "not in search" || fail "in search"
bma hidden_from_admins $SALES 0

echo "3. archived is read only"
r=$($T adminw change_status "{\"ids\":[$CS],\"status\":\"closed\"}"); echo "$r" | grep -q "archived and read only" && ok "change_status refused" || fail "$r"
r=$($T adminw delete_conversation "{\"ids\":[$CS],\"confirm_delete\":true}"); echo "$r" | grep -q "archived and read only" && [ "$(q "select state from conversations where id=$CS")" = 2 ] && ok "delete_conversation refused" || fail "$r"
r=$($T adminw assign "{\"ids\":[$CS],\"assignee\":\"me\"}"); echo "$r" | grep -q "archived and read only" && ok "assign refused" || fail "$r"
r=$($T adminw add_note "{\"id\":$CS,\"text\":\"x\"}"); echo "$r" | grep -qE "not available|archived" && ok "add_note refused" || fail "$r"
r=$($T adminw save_draft "{\"id\":$CS,\"text\":\"x\"}"); echo "$r" | grep -qE "not available|archived" && ok "save_draft refused" || fail "$r"
r=$($T adminw move_conversation "{\"ids\":[$C],\"mailbox_id\":$SALES}"); echo "$r" | grep -q "does not offer it in Move" && [ "$(q "select mailbox_id from conversations where id=$C")" = "$SUPPORT" ] && ok "move_conversation into the archived mailbox refused" || fail "$r"
r=$($T adminw merge_conversations "{\"into_id\":$C,\"ids\":[$CS],\"confirm_merge\":true}"); echo "$r" | grep -q "archived and read only" && [ "$(q "select state from conversations where id=$CS")" = 2 ] && ok "merge_conversations out of the archived mailbox refused" || fail "$r"
r=$($T adminw merge_conversations "{\"into_id\":$CS,\"ids\":[$C],\"confirm_merge\":true}"); echo "$r" | grep -q "archived and read only" && [ "$(q "select state from conversations where id=$C")" = 2 ] && ok "merge_conversations into the archived mailbox refused" || fail "$r"
[ "$(q "select concat(status,'/',ifnull(user_id,'-'),'/',(select count(*) from threads where conversation_id=$CS)) from conversations where id=$CS")" = "1/-/1" ] && ok "nothing changed on Sales" || fail "Sales changed: $(q "select concat(status,'/',ifnull(user_id,'-')) from conversations where id=$CS")"
r=$($T adminw move_conversation "{\"ids\":[$CS],\"mailbox_id\":$SUPPORT}"); echo "$r" | grep -q '"Moved."' && [ "$(q "select mailbox_id from conversations where id=$CS")" = "$SUPPORT" ] && ok "move_conversation out of the archived mailbox allowed, as in FreeScout" || fail "$r"

echo "4. sending switched off on a mailbox that is not archived"
bma send_enabled $SUPPORT 0
$T admin list_mailboxes | python3 -c "import json,sys; m={x['name']:x for x in json.load(sys.stdin)['mailboxes']}; assert m['Support']['sending_enabled'] is False" && ok "sending_enabled false" || fail "sending_enabled"
r=$($T agentw add_note "{\"id\":$C,\"text\":\"note with sending off\"}"); echo "$r" | grep -q '"ok": true' && ok "add_note still allowed" || fail "$r"
r=$($T agentw save_draft "{\"id\":$C,\"text\":\"x\"}"); echo "$r" | grep -q "Replying is not available" && ok "reply draft refused (Reply hidden, as in FreeScout)" || fail "$r"
r=$($T agentw change_status "{\"ids\":[$C],\"status\":\"pending\"}"); echo "$r" | grep -q '"ok": true' && ok "status change allowed" || fail "$r"
bma send_enabled $SUPPORT 1

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
