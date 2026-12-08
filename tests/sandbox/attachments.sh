#!/usr/bin/env bash
# get_attachment: image, text, legacy encoding, other files, missing files, and access (other
# mailbox, someone else's draft, hidden thread). Reseeds the sandbox first.
set -u
APP=${FREESCOUT_SANDBOX_APP:-$HOME/freescout-sandbox/app}; D=$(cd "$(dirname "$0")" && pwd); T=$D/mcp.sh
q() { mysql freescout -N -e "$1"; }
php_app() { php -r 'require "'$APP'/vendor/autoload.php"; $app = require "'$APP'/bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); '"$1"; }
ok() { echo "  ok   $*"; }; fail() { echo "  FAIL $*"; FAILED=1; }; FAILED=0
raw() { source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"; curl -s -X POST $FREESCOUT_SANDBOX_URL/webdados-mcp-connector -H "Authorization: Bearer $FREESCOUT_SANDBOX_AGENT_TOKEN" -H 'Content-Type: application/json' \
  -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"get_attachment\",\"arguments\":{\"attachment_id\":$1}}}"; }
php $D/seed.php $APP --reset > /dev/null
C=$(q "select id from conversations where subject='Order 1234 arrived damaged'")
SALES_C=$(q "select c.id from conversations c join mailboxes m on m.id=c.mailbox_id where m.email='sales@sandbox.test' limit 1")
CUST_T=$(q "select id from threads where conversation_id=$C and type=1 order by id limit 1")
SALES_T=$(q "select id from threads where conversation_id=$SALES_C order by id limit 1")
ADMIN=$(q "select id from users where email='admin@sandbox.test'")

# A 1x1 PNG, a UTF-8 CSV, a Windows-1252 text file, a PDF, and copies on threads the agent cannot see.
ids=$(php_app '
$png = base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==");
$draft = \App\Thread::find('$CUST_T')->replicate(); $draft->state = \App\Thread::STATE_DRAFT; $draft->type = \App\Thread::TYPE_MESSAGE; $draft->created_by_user_id = '$ADMIN'; $draft->save();
$hidden = \App\Thread::find('$CUST_T')->replicate(); $hidden->state = \App\Thread::STATE_HIDDEN; $hidden->save();
$a = function ($name, $mime, $data, $thread) { return \App\Attachment::create($name, $mime, null, $data, null, false, $thread)->id; };
echo implode(" ", [
  $a("photo.png", "image/png", $png, '$CUST_T'),
  $a("orders.csv", "application/octet-stream", "order;total\n1234;49,90 €\n", '$CUST_T'),
  $a("old.txt", "text/plain", "Encomenda n\xBA 1234, pe\xE7a partida", '$CUST_T'),
  $a("invoice.pdf", "application/pdf", "%PDF-1.4 test", '$CUST_T'),
  $a("sales.png", "image/png", $png, '$SALES_T'),
  $a("draft.png", "image/png", $png, $draft->id),
  $a("hidden.png", "image/png", $png, $hidden->id),
  $a("gone.txt", "text/plain", "x", '$CUST_T'),
]);')
read PNG CSV OLD PDF SALESA DRAFTA HIDDENA GONE <<< "$ids"
q "update threads set has_attachments=1 where id=$CUST_T"
php_app "\$x = \App\Attachment::find($GONE); \App\Attachment::getDisk()->delete(\$x->getStorageFilePath());"

echo "1. listed"
$T agent get_conversation "{\"id\":$C}" | grep -q '"photo.png"' && ok "get_conversation lists the attachment ids" || fail "not listed"

echo "2. image"
r=$(raw $PNG)
echo "$r" | python3 -c "
import json,sys; r=json.load(sys.stdin)['result']; c=r['content']
assert c[1]['type']=='image' and c[1]['mimeType']=='image/png' and len(c[1]['data'])>20
assert r['structuredContent']['content']=='image' and '_mcp_content' not in r['structuredContent'] and '_mcp_content' not in c[0]['text']" \
  && ok "image block after the JSON, not in structuredContent" || fail "$(echo "$r" | head -c 300)"

echo "3. text"
$T agent get_attachment "{\"attachment_id\":$CSV}" | python3 -c "import json,sys; d=json.load(sys.stdin); assert d['content']=='text' and '1234;49,90 €' in d['text'] and not d['text_truncated'] and d['content_notice']" \
  && ok "CSV sent as octet-stream read as text" || fail "csv"
$T agent get_attachment "{\"attachment_id\":$OLD}" | python3 -c "import json,sys; d=json.load(sys.stdin); assert 'Encomenda nº 1234, peça partida' in d['text'], d['text']" \
  && ok "Windows-1252 text converted to UTF-8" || fail "encoding"

echo "4. other files"
$T agent get_attachment "{\"attachment_id\":$PDF}" | python3 -c "import json,sys; d=json.load(sys.stdin); assert d['content']=='not_included' and d['size']>0 and 'text' not in d" \
  && ok "PDF: name, type and size only" || fail "pdf"
$T agent get_attachment "{\"attachment_id\":$GONE}" | grep -q '"missing"' && ok "missing file reported" || fail "missing"

echo "5. access"
for x in "$SALESA:other mailbox" "$DRAFTA:someone else's draft" "$HIDDENA:hidden thread" "999999:unknown id"; do
  $T agent get_attachment "{\"attachment_id\":${x%%:*}}" | grep -q "no access" && ok "refused: ${x#*:}" || fail "readable: ${x#*:}"
done
$T admin get_attachment "{\"attachment_id\":$SALESA}" | grep -q '"image"' && ok "admin reads the Sales attachment" || fail "admin"

echo; [ $FAILED = 0 ] && echo "ALL OK" || echo "SOME CHECKS FAILED"
