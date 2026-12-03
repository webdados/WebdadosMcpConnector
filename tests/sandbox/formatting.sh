#!/usr/bin/env bash
# Formatted text and draft recipients: Markdown in, the reply editor's own HTML stored, Markdown
# back from get_conversation; updates that keep formatting and recipients changed in FreeScout;
# and FreeScout's real reply editor (editor.js, headless Chromium) opening and saving what the
# connector wrote without changing it. Needs writes and sending on, the agent tokens, and Node with
# Playwright (PLAYWRIGHT_MODULE if Node does not find it). Converter details: ../formatting.php.
# Usage: formatting.sh   (reseeds the sandbox first)
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
set -a; source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; set +a
q() { mysql freescout -N --raw -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
# json '<python expression>': builds tool arguments without shell quoting trouble.
json() { python3 -c "import json; print(json.dumps($1))"; }
field() { python3 -c "import json,sys; d=json.load(sys.stdin); print(json.dumps(d.get('$1')) if not isinstance(d.get('$1'), (str, int)) else d.get('$1'))"; }
body() { q "select body from threads where id=$1"; }
editor() { node "$D/editor.js" "$@" 2>&1; }
# Changes a draft's CC as FreeScout's editor saves it: core's save_draft with the draft's own fields.
editor_cc() {
	php_app "\$t = App\Thread::find($1); \$c = \$t->conversation; \$p = ['conversation_id' => \$c->id, 'mailbox_id' => \$c->mailbox_id, 'thread_id' => \$t->id, 'type' => \$c->type, 'body' => \$t->body, 'to' => \$t->getToFirst(), 'cc' => ['$2'], 'bcc' => []];
		if (\$c->isDraft()) { \$p += ['is_create' => 1, 'subject' => \$c->subject]; \$p['to'] = \$t->getToArray(); }
		\$r = Modules\WebdadosMcpConnector\Support\CoreAjax::call(App\User::find(\$t->created_by_user_id), 'save_draft', \$p); echo \$r['status'];"
}
php $D/seed.php $APP --reset > /dev/null
php_app "\Option::set('webdadosmcpconnector.writes_enabled', true);"
SUPPORT=$(q "select id from mailboxes where email='support@sandbox.test'")
php_app "\Option::set('bettermailboxarchive.send_enabled_mailbox_$SUPPORT', '1');"
id_of() { q "select id from conversations where subject='$1'"; }
C_CC=$(id_of 'Order 1234 arrived damaged'); C_VAT=$(id_of 'Invoice needs a VAT number'); C_AZORES=$(id_of 'Shipping to the Azores'); C_ACCOUNT=$(id_of 'Question about my account')

echo "1. save_draft keeps the draft's own recipients (#16)"
DR=$($T agentw save_draft "{\"id\":$C_CC,\"text\":\"Hi Ana\"}" | field draft_id)
[ "$(q "select cc from threads where id=$DR")" = '["pedro.silva@example.com"]' ] && ok "a new draft gets the conversation's CC" || fail "new draft CC: $(q "select cc from threads where id=$DR")"
[ "$(editor_cc $DR maria@example.com)" = success ] && [ "$(q "select cc from threads where id=$DR")" = '["maria@example.com"]' ] && ok "CC changed on the draft, as in the editor" || fail "could not change the CC"
r=$($T agentw save_draft "{\"id\":$C_CC,\"draft_id\":$DR,\"text\":\"Hi Ana, updated\"}")
[ "$(q "select cc from threads where id=$DR")" = '["maria@example.com"]' ] && ok "updating the text keeps the draft's CC" || fail "CC lost: $(q "select ifnull(cc,'') from threads where id=$DR")"
[ "$(echo "$r" | field cc)" = '["maria@example.com"]' ] && [ "$(echo "$r" | field to)" = '["ana.silva@example.com"]' ] && ok "the result reports the draft's recipients" || fail "$r"
[ "$(q "select cc from conversations where id=$C_CC")" = '["pedro.silva@example.com"]' ] && ok "conversation CC untouched" || fail "conversation CC changed"
$T agentw save_draft "{\"id\":$C_CC,\"draft_id\":$DR,\"text\":\"Hi Ana\",\"cc\":[\"New@Example.com\"],\"bcc\":[\"boss@example.com\"]}" > /dev/null
[ "$(q "select concat(cc,bcc) from threads where id=$DR")" = '["new@example.com"]["boss@example.com"]' ] && ok "cc and bcc given replace them" || fail "$(q "select concat(ifnull(cc,''),ifnull(bcc,'')) from threads where id=$DR")"
r=$($T agentw save_draft "{\"id\":$C_CC,\"draft_id\":$DR,\"text\":\"Hi Ana\",\"cc\":[\"not an address\"]}"); echo "$r" | grep -q "invalid email address" && ok "invalid cc refused" || fail "$r"

echo "2. save_new_conversation_draft keeps what it is not given (#16)"
r=$($T agentw save_new_conversation_draft "{\"mailbox_id\":$SUPPORT,\"to\":\"new.customer@example.com\",\"subject\":\"Your quote\",\"text\":\"Hello\",\"cc\":[\"a@example.com\"]}")
NC=$(echo "$r" | field id); ND=$(echo "$r" | field draft_id)
[ "$(editor_cc $ND b@example.com)" = success ] && ok "CC changed on the draft, as on the New Conversation page" || fail "could not change the CC"
r=$($T agentw save_new_conversation_draft "{\"id\":$NC,\"text\":\"Hello again\"}")
[ "$(q "select concat(\`to\`,cc) from threads where id=$ND")" = '["new.customer@example.com"]["b@example.com"]' ] && [ "$(q "select subject from conversations where id=$NC")" = "Your quote" ] && ok "only the text changed: To, CC and subject kept" || fail "$r"

echo "3. Markdown in, the editor's HTML stored"
MD='Hi John,

Here is the **corrected invoice** with the _VAT number_:
- [Invoice 12](https://example.com/inv?id=12&v=2)
- PDF attached

<b>Not HTML</b> & [no](javascript:alert(1))'
HTML='<div>Hi John,</div><div><br></div><div>Here is the <b>corrected invoice</b> with the <i>VAT number</i>:</div><ul><li><a href="https://example.com/inv?id=12&amp;v=2">Invoice 12</a></li><li>PDF attached</li></ul><div><br></div><div>&lt;b&gt;Not HTML&lt;/b&gt; &amp; [no](javascript:alert(1))</div>'
r=$($T agentw save_draft "$(json "{'id': $C_VAT, 'text': '''$MD'''}")"); DV=$(echo "$r" | field draft_id)
[ "$(body $DV)" = "$HTML" ] && ok "stored as the editor writes it" || fail "stored: $(body $DV)"
md=$($T agentw get_conversation "{\"id\":$C_VAT}" | python3 -c "import json,sys; print([t for t in json.load(sys.stdin)['threads'] if t['id']==$DV][0]['markdown'])")
# Text that would read as a link is escaped, so it stays text when the Markdown is sent back.
[ "$md" = "${MD/\[no\](/\\[no\\](}" ] && ok "get_conversation returns the same Markdown" || fail "markdown: $md"
$T agentw get_conversation "{\"id\":$C_VAT}" | python3 -c "import json,sys; ts=json.load(sys.stdin)['threads']; assert all('markdown' not in t for t in ts if t['kind']=='customer_message'); assert [t for t in ts if t['kind']=='note' and 'markdown' not in t]" && ok "no markdown for customer messages, nor for notes without formatting" || fail "markdown where it adds nothing"
out=$(editor reopen $C_VAT $DV)
[ "$(body $DV)" = "$HTML" ] && echo "$out" | grep -qF "POSTED $(json "'''$HTML'''")" && ok "the editor opens it and saves it unchanged" || fail "after the editor: $(body $DV) / $out"

echo "4. What the editor types, read and updated through the connector"
out=$(editor type $C_AZORES); DT=$(q "select id from threads where conversation_id=$C_AZORES and state=1 order by id desc limit 1")
typed=$(body $DT)
echo "$typed" | grep -q '<b>bold</b>' && echo "$typed" | grep -q '<ul><li>item one</li>' && echo "$typed" | grep -q '<a href="https://example.com/a?b=1&amp;c=2"' && ok "typed in the editor: $typed" || fail "typed: $typed / $out"
md=$($T agentw get_conversation "{\"id\":$C_AZORES}" | python3 -c "import json,sys; print([t for t in json.load(sys.stdin)['threads'] if t['id']==$DT][0]['markdown'])")
echo "$md" | grep -qF 'Plain **bold** and _italic_' && echo "$md" | grep -qF -- '- item one' && echo "$md" | grep -qF '[our site](https://example.com/a?b=1&c=2)' && ok "read back as Markdown" || fail "markdown: $md"
r=$($T agentw save_draft "$(json "{'id': $C_AZORES, 'draft_id': $DT, 'text': '''$md'''.replace('Hello Ana,', 'Hello Maria,')}")")
after=$(body $DT)
echo "$after" | grep -q '<div>Hello Maria,</div>' && echo "$after" | grep -q '<b>bold</b>' && echo "$after" | grep -q '<i>italic</i>' && echo "$after" | grep -q '<ul><li>item one</li><li>item two</li></ul>' && echo "$after" | grep -q '<a href="https://example.com/a?b=1&amp;c=2">our site</a>' && ok "updated from its Markdown: formatting kept" || fail "after update: $after / $r"
editor reopen $C_AZORES $DT > /dev/null; [ "$(body $DT)" = "$after" ] && ok "the editor opens and saves it unchanged" || fail "after the editor: $(body $DT)"

echo "5. Updates never remove formatting in silence"
r=$($T agentw save_draft "{\"id\":$C_AZORES,\"draft_id\":$DT,\"text\":\"Hello Maria, plain now.\"}")
echo "$r" | grep -q "has bold, italic, links or lists" && [ "$(body $DT)" = "$after" ] && ok "plain text over a formatted draft refused, draft unchanged" || fail "$r"
$T agentw save_draft "{\"id\":$C_AZORES,\"draft_id\":$DT,\"text\":\"Hello Maria, plain now.\",\"discard_formatting\":true}" > /dev/null
[ "$(body $DT)" = '<div>Hello Maria, plain now.</div>' ] && ok "replaced when the user agreed (discard_formatting)" || fail "$(body $DT)"
# Underline added in FreeScout, which Markdown cannot carry.
q "update threads set body='<div>Hi <u>Maria</u>, see our site&nbsp;for the rates &amp; zones.</div>' where id=$DT"
$T agentw get_conversation "{\"id\":$C_AZORES}" | python3 -c "import json,sys; t=[t for t in json.load(sys.stdin)['threads'] if t['id']==$DT][0]; assert t['markdown_omits']==['underline'], t" && ok "get_conversation lists what Markdown omits" || fail "no markdown_omits"
r=$($T agentw save_draft "{\"id\":$C_AZORES,\"draft_id\":$DT,\"text\":\"Hi **Maria**, see our site.\"}")
echo "$r" | grep -q "underline" && echo "$r" | grep -q 'edits' && ok "rewriting it whole refused, pointing to edits" || fail "$r"
$T agentw save_draft "$(json "{'id': $C_AZORES, 'draft_id': $DT, 'edits': [{'find': 'our site for the rates', 'replace': '[our site](https://example.com/rates) for the **rates**'}], 'append': 'Thanks,\n- **Webdados**'}")" > /dev/null
EXPECTED='<div>Hi <u>Maria</u>, see <a href="https://example.com/rates">our site</a> for the <b>rates</b> &amp; zones.</div><div><br></div><div>Thanks,</div><ul><li><b>Webdados</b></li></ul>'
[ "$(body $DT)" = "$EXPECTED" ] && ok "edits and append change only their part, underline kept" || fail "$(body $DT)"
r=$($T agentw save_draft "{\"id\":$C_AZORES,\"draft_id\":$DT,\"edits\":[{\"find\":\"Hi Maria\",\"replace\":\"Hello\"}]}"); echo "$r" | grep -q "crosses a change of style" && ok "a passage across styles refused" || fail "$r"
editor reopen $C_AZORES $DT > /dev/null; [ "$(body $DT)" = "$EXPECTED" ] && ok "the editor opens and saves it unchanged" || fail "after the editor: $(body $DT)"
r=$($T agentw save_draft "{\"id\":$C_AZORES,\"text\":\"x\",\"edits\":[{\"find\":\"a\",\"replace\":\"b\"}]}"); echo "$r" | grep -q "existing draft" && ok "edits without a draft refused" || fail "$r"

echo "6. Notes and new conversations"
$T agentw add_note "{\"id\":$C_ACCOUNT,\"text\":\"Checked: **paid**\n\n1. refund\n2. close\"}" > /dev/null
[ "$(q "select body from threads where conversation_id=$C_ACCOUNT and type=3 order by id desc limit 1")" = '<div>Checked: <b>paid</b></div><div><br></div><ol><li>refund</li><li>close</li></ol>' ] && ok "note stored as the editor writes it" || fail "$(q "select body from threads where conversation_id=$C_ACCOUNT and type=3 order by id desc limit 1")"
q "update threads set body='<div><b>Hello</b> there</div>' where id=$ND"
r=$($T agentw save_new_conversation_draft "{\"id\":$NC,\"text\":\"Hello there\"}"); echo "$r" | grep -q "has bold" && ok "new-conversation draft: formatting kept too" || fail "$r"
$T agentw save_new_conversation_draft "{\"id\":$NC,\"append\":\"See [the quote](https://example.com/q)\"}" > /dev/null
[ "$(body $ND)" = '<div><b>Hello</b> there</div><div><br></div><div>See <a href="https://example.com/q">the quote</a></div>' ] && ok "appended to it" || fail "$(body $ND)"

echo "7. Sending"
r=$($T agents send_reply "$(json "{'id': $C_ACCOUNT, 'text': 'Your account is **active**.\n\n- [Log in](https://example.com/login)', 'cc': ['copy@example.com'], 'confirm_send': True}")")
TH=$(echo "$r" | field thread_id)
[ "$(body $TH)" = '<div>Your account is <b>active</b>.</div><div><br></div><ul><li><a href="https://example.com/login">Log in</a></li></ul>' ] && ok "reply sent as the editor writes it" || fail "$(body $TH) / $r"
[ "$(echo "$r" | field cc)" = '["copy@example.com"]' ] && [ "$(q "select cc from threads where id=$TH")" = '["copy@example.com"]' ] && ok "cc given, and reported from the reply" || fail "$r"
r=$($T agents send_reply "$(json "{'id': $C_ACCOUNT, 'text': 'Your account is **active**.\n\n- [Log in](https://example.com/login)', 'confirm_send': True}")"); echo "$r" | grep -q "a few minutes ago" && ok "the same text again is refused" || fail "$r"
before=$(body $DT); r=$($T agents send_draft "{\"draft_id\":$DT,\"confirm_send\":true}")
[ "$(q "select concat(state,'/',body) from threads where id=$DT")" = "2/$before" ] && ok "send_draft sends the formatted draft exactly as it is" || fail "$r"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
