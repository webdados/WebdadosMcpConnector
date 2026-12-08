#!/usr/bin/env bash
# Calls the sandbox MCP endpoint: mcp.sh <admin|agent|agentw|adminw (write scope)|agents (send scope)> <tool> '<json arguments>'
# Tokens and URL come from "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}".
source "${FREESCOUT_SANDBOX_ENV:-$HOME/.freescout-sandbox.env}"
who=$1; tool=$2; args=${3:-{\}}
case "$who" in admin) t=$FREESCOUT_SANDBOX_ADMIN_TOKEN;; agentw) t=$FREESCOUT_SANDBOX_AGENT_WRITE_TOKEN;; adminw) t=$FREESCOUT_SANDBOX_ADMIN_WRITE_TOKEN;; agents) t=$FREESCOUT_SANDBOX_AGENT_SEND_TOKEN;; *) t=$FREESCOUT_SANDBOX_AGENT_TOKEN;; esac
curl -s -X POST "$FREESCOUT_SANDBOX_URL/webdados-mcp-connector" -H "Authorization: Bearer $t" -H 'Content-Type: application/json' \
  -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/call\",\"params\":{\"name\":\"$tool\",\"arguments\":$args}}" \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); r=d.get("result",d); print(json.dumps(r.get("structuredContent", r), indent=1, ensure_ascii=False))'
