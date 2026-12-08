# Sandbox tests

End-to-end checks against a FreeScout test install (not a production one: they reseed it).

- `seed.php <freescout path> [--reset]` creates the test data (two mailboxes, customers, conversations).
- Each `*.sh` runs one area and prints `ALL OK` or the failures: `oauth-flow.sh`, `write-tools.sh`, `move-merge.sh`, `connections.sh`, `sending.sh`, `new-conversation.sh`, `formatting.sh`, `hooks.sh`, `settings.sh`, `attachments.sh`, `limits.sh`, `cleanup.sh`, `cimd.sh` (needs internet: it fetches Claude's real document), and with the related modules installed `bma.sh` (Better Mailbox Archive), `sendlater.sh`, `woocommerce.sh`, `savedreplies.sh`.
- `McpTestHooks/` is a small module for the test install that exercises the connector's hooks. Link it into the install's `Modules` folder and activate it: `hooks.sh`, `limits.sh` and `cimd.sh` need it.
- `formatting.sh` also drives FreeScout's real reply editor in headless Chromium through `editor.js`, to check that what the connector writes opens and saves in the editor unchanged. It needs Node with Playwright; set `PLAYWRIGHT_MODULE` to the `playwright` package's path when Node does not find it.
- The Markdown converter itself is checked without FreeScout by `php ../formatting.php`.
- PHP compatibility is checked by `../php-compat.sh`, not here.

Settings come from a shell file, `$FREESCOUT_SANDBOX_ENV` (default `~/.freescout-sandbox.env`): `FREESCOUT_SANDBOX_URL`, the admin and agent emails and passwords, and personal tokens created with `php artisan webdadosmcpconnector:create-token` (`FREESCOUT_SANDBOX_ADMIN_TOKEN`, `_AGENT_TOKEN`, `_AGENT_WRITE_TOKEN`, `_ADMIN_WRITE_TOKEN`, `_AGENT_SEND_TOKEN`). The test install is at `$FREESCOUT_SANDBOX_APP` (default `~/freescout-sandbox/app`).
- `apache.sh` checks discovery through Apache with FreeScout's app folder as the web root, as many installs serve it: FreeScout's root `.htaccess` keeps any path with `.well-known` away from the application there, which PHP's built-in server cannot show. It needs the same install served by Apache at `FREESCOUT_SANDBOX_APACHE_URL` (default `http://127.0.0.1:8897`).
- The test server must be started with Laravel's router, or the OAuth metadata routes 404: `cd ~/freescout-sandbox/app && php -S 127.0.0.1:8898 -t public server.php`. Clear the cache (`php artisan cache:clear`) between suites, or the connection limits (30 changes a minute, 20 emails an hour) make later suites fail.
