#!/usr/bin/env bash
# move_conversation, merge_conversations and repeated write calls, on freshly seeded data.
# Needs McpTestHooks active, writes_enabled on and the agent and admin write tokens in "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}".
# Usage: move-merge.sh   (reseeds the sandbox first)
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
agent_can_delete() { php_app "\$u = App\User::find(2); \$u->permissions = [App\User::PERM_DELETE_CONVERSATIONS => $1]; \$u->save();"; }
forget_last_write() { (cd "$APP" && php artisan cache:clear > /dev/null); }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
php $D/seed.php $APP --reset > /dev/null
forget_last_write
id_of() { q "select id from conversations where subject='$1'"; }
C_CC=$(id_of 'Order 1234 arrived damaged'); C_VAT=$(id_of 'Invoice needs a VAT number'); C_AZ=$(id_of 'Shipping to the Azores'); C_CLOSED=$(id_of 'Change delivery address'); C_SALES=$(id_of 'Bulk order quote for 200 frames')
SUPPORT=$(q "select id from mailboxes where email='support@sandbox.test'"); SALES=$(q "select id from mailboxes where email='sales@sandbox.test'")

echo "1. Tools offered"
r=$(source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}')
echo "$r" | python3 -c 'import json,sys; t={x["name"]:x for x in json.load(sys.stdin)["result"]["tools"]}; assert "move_conversation" in t and t["merge_conversations"]["annotations"]["destructiveHint"] is True' && ok "move and merge offered, merge marked destructive" || fail "tools/list"
n=$(source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_TOKEN" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' | grep -c 'merge_conversations')
[ "$n" = 0 ] && ok "read-only token has neither" || fail "read-only token sees merge"

echo "2. move_conversation"
r=$($T agentw move_conversation "{\"ids\":[$C_VAT],\"mailbox_id\":$SALES}"); echo "$r" | grep -q "no access" && [ "$(q "select mailbox_id from conversations where id=$C_VAT")" = "$SUPPORT" ] && ok "agent: not to a mailbox they cannot see" || fail "$r"
r=$($T adminw move_conversation "{\"ids\":[$C_VAT,999999],\"mailbox_id\":$SALES}")
echo "$r" | grep -q '"Moved."' && echo "$r" | grep -q '"ok": false' && ok "admin: moved, with a result per conversation" || fail "$r"
[ "$(q "select mailbox_id from conversations where id=$C_VAT")" = "$SALES" ] && ok "stored in Sales" || fail "not moved"
[ "$(q "select ifnull(user_id,'none') from conversations where id=$C_VAT")" = none ] && ok "unassigned by FreeScout: the agent has no access to Sales" || fail "assignee kept: $(q "select user_id from conversations where id=$C_VAT")"
[ "$(q "select count(*) from webdadosmcpconnector_audit where tool='move_conversation' and conversation_id=$C_VAT and success=1")" = 1 ] && ok "audited" || fail "not audited"
r=$($T adminw move_conversation "{\"ids\":[$C_VAT],\"mailbox_id\":$SALES}"); echo "$r" | grep -q "Already in that mailbox" && ok "moving again is harmless" || fail "$r"
$T adminw move_conversation "{\"ids\":[$C_VAT],\"mailbox_id\":$SUPPORT}" > /dev/null; [ "$(q "select mailbox_id from conversations where id=$C_VAT")" = "$SUPPORT" ] && ok "moved back" || fail "not moved back"
r=$($T adminw move_conversation "{\"ids\":[$C_VAT],\"mailbox_id\":999999}"); echo "$r" | grep -q "no access" && ok "unknown mailbox refused" || fail "$r"
# A module that leaves a mailbox out of FreeScout's Move window leaves it out here too.
php_app "\Option::set('mcptesthooks.no_move_mailbox', $SALES);"
r=$($T adminw move_conversation "{\"ids\":[$C_VAT],\"mailbox_id\":$SALES}")
php_app "\Option::remove('mcptesthooks.no_move_mailbox');"
echo "$r" | grep -q "does not offer it in Move" && [ "$(q "select mailbox_id from conversations where id=$C_VAT")" = "$SUPPORT" ] && ok "mailbox left out of the Move window refused (McpTestHooks)" || fail "$r"

echo "3. merge_conversations"
agent_can_delete false
r=$($T agentw merge_conversations "{\"into_id\":$C_VAT,\"ids\":[$C_CC]}"); echo "$r" | grep -q "not allowed to change and delete" && ok "no delete permission: refused" || fail "$r"
agent_can_delete true
r=$($T agentw merge_conversations "{\"into_id\":$C_VAT,\"ids\":[$C_CC,$C_SALES,$C_VAT]}")
echo "$r" | python3 -c '
import json,sys; d=json.load(sys.stdin)
assert d["merged"] is False and len(d["conversations"])==1
assert any("Different customer" in w for w in d["conversations"][0]["warnings"])
m={str(x.get("id")):x for x in d["results"]}; assert m["'$C_VAT'"]["ok"] is False and any(not x["ok"] for x in d["results"] if x.get("id")=='$C_SALES')' && ok "preview: one to merge, customer warning, no access and self refused" || fail "$r"
[ "$(q "select state from conversations where id=$C_CC")" = 2 ] && [ "$(q "select count(*) from threads where conversation_id=$C_CC")" = 1 ] && ok "preview changed nothing" || fail "preview changed data"
n_cc=$(q "select count(*) from threads where conversation_id=$C_CC"); n_vat=$(q "select count(*) from threads where conversation_id=$C_VAT")
r=$($T agentw merge_conversations "{\"into_number\":$($T agentw get_conversation "{\"id\":$C_VAT}" | python3 -c "import json,sys; print(json.load(sys.stdin)['number'])"),\"ids\":[$C_CC],\"confirm_merge\":true}")
echo "$r" | grep -q '"merged": true' && echo "$r" | grep -q 'Merged into' && ok "merged" || fail "$r"
[ "$(q "select state from conversations where id=$C_CC")" = 3 ] && ok "merged-in conversation in Deleted" || fail "state $(q "select state from conversations where id=$C_CC")"
[ "$(q "select count(*) from threads where conversation_id=$C_VAT")" = $((n_vat + n_cc + 1)) ] && [ "$(q "select count(*) from threads where conversation_id=$C_VAT and type=4 and action_type=4")" = 1 ] && ok "threads moved, FreeScout's merge line added" || fail "threads: $(q "select count(*) from threads where conversation_id=$C_VAT") (expected $((n_vat + n_cc + 1)))"
[ "$(q "select count(*) from webdadosmcpconnector_audit where tool='merge_conversations' and conversation_id=$C_CC and success=1")" = 1 ] && ok "audited" || fail "not audited"
$T agentw change_status "{\"ids\":[$C_AZ],\"status\":\"active\"}" > /dev/null
r=$($T agentw merge_conversations "{\"into_id\":$C_VAT,\"ids\":[$C_CC],\"confirm_merge\":true}"); echo "$r" | grep -q "Already merged" && ok "merging again is harmless" || fail "$r"
r=$($T agentw merge_conversations "{\"into_id\":$C_VAT,\"into_number\":1,\"ids\":[$C_AZ]}"); echo "$r" | grep -q "not both" && ok "into_id and into_number together refused" || fail "$r"
agent_can_delete false

echo "4. Repeated calls"
forget_last_write
before=$(q "select count(*) from threads where conversation_id=$C_AZ and type=3")
$T agentw add_note "{\"id\":$C_AZ,\"text\":\"Carrier quote asked.\"}" > /dev/null
r=$($T agentw add_note "{\"id\":$C_AZ,\"text\":\"Carrier quote asked.\"}")
[ "$(q "select count(*) from threads where conversation_id=$C_AZ and type=3")" = $((before + 1)) ] && echo "$r" | grep -q "repeated_call" && ok "same note twice in a row: written once, repeat marked" || fail "notes: $(q "select count(*) from threads where conversation_id=$C_AZ and type=3") / $r"
h=$(q "select count(*) from threads where conversation_id=$C_AZ and type=4 and action_type=1")
for s in closed active closed; do $T agentw change_status "{\"ids\":[$C_AZ],\"status\":\"$s\"}" > /dev/null; done
[ "$(q "select status from conversations where id=$C_AZ")" = 3 ] && [ "$(q "select count(*) from threads where conversation_id=$C_AZ and type=4 and action_type=1")" = $((h + 3)) ] && ok "closed, active, closed: all three done" || fail "status changes: $(q "select count(*) from threads where conversation_id=$C_AZ and type=4 and action_type=1") (was $h)"
r=$($T agentw add_note "{\"id\":999999,\"text\":\"x\"}"); r2=$($T agentw add_note "{\"id\":999999,\"text\":\"x\"}"); echo "$r2" | grep -q "no access" && ! echo "$r2" | grep -q repeated_call && ok "a refused call is not remembered" || fail "$r2"

[ "$FAILED" = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
