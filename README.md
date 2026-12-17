# Webdados MCP Connector for FreeScout

FreeScout module that turns your help desk into an MCP server, so AI assistants (Claude, ChatGPT, Cursor or any other app that supports MCP connectors) can work your mailboxes. Each person connects as their own FreeScout user and keeps their own permissions: the assistant sees and changes only what that user can see and change in FreeScout.

No paid API module, no extra server, nothing to install on anyone's computer.

## What the assistant can do

**Read** (always available):

- `whoami`: the FreeScout user it acts as, and what the connection may do.
- `list_mailboxes`: mailboxes, folders and the same counts as the sidebar.
- `search_conversations`: FreeScout's own search, with filters for mailbox, status, assignee, customer, dates and attachments.
- `get_conversation`: one conversation with its messages, notes and history. A long one is read in pages, from the newest threads back.
- `get_customer`: a customer and their latest conversations.
- `get_attachment`: one attachment. Images (up to 5 MB) come back as an image, text files as text (the first 200 KB), any other file as its name, type and size.
- `list_users`: the agents who can be assigned in a mailbox.
- With the WooCommerce module: `get_customer_orders`, the customer's recent orders, as in the sidebar. Addresses and phone numbers only when an administrator turns on **Customer addresses in orders**.
- With the Saved Replies module: `list_saved_replies` and `get_saved_reply`, and the mailbox's default template in `get_conversation`.
- With the Send Later module: scheduled replies are shown as scheduled, with their date, not as sent.
- With Better Mailbox Archive: hidden mailboxes are left out, and archived ones refuse changes, as in FreeScout.

**Write** (when an administrator allows changes, and the user allows changes when connecting):

- `change_status` and `assign`: one or more conversations at a time.
- `move_conversation`: moves one or more conversations to another mailbox, as FreeScout's Move does. Only the mailboxes FreeScout's Move window offers the user are accepted, so never a mailbox they cannot see, nor one another module leaves out of that list (an archived mailbox with Better Mailbox Archive).
- `merge_conversations`: merges one or more conversations into another, as FreeScout's Merge does. Called without `confirm_merge`, it changes nothing and shows the conversations, with a warning when the customers or the mailboxes differ; the merge happens only on a second call with `confirm_merge: true`. Needs permission to change the conversations and to delete the ones merged in, since a merge empties them and moves them to the Deleted folder. A merge cannot be undone.
- `delete_conversation`: moves one or more conversations to the mailbox's Deleted folder, as FreeScout's Delete does, so they can be restored there. Needs FreeScout's permission to delete conversations, and `confirm_delete: true` on every call. Deleting forever is not offered.
- `add_note`: internal notes, never emailed.
- `save_draft` and `discard_draft`: reply drafts, never sent; a person reviews and sends them in FreeScout. Updating a draft keeps its own recipients, including any changed in FreeScout, unless new `cc` or `bcc` are given.
- `save_new_conversation_draft`: starts a new email conversation with a customer from a mailbox, saved as a draft in its Drafts folder and never sent; a person reviews and sends it in FreeScout. Called again with its `id`, it updates the draft, keeping whatever it is not given.

**Send** (when an administrator allows changes and sending, the person allows sending when connecting, and the assistant is told to send each email):

- `send_reply`: email a reply to the conversation's customer, with its CC and BCC, or the `cc` and `bcc` given.
- `send_draft`: send one of your saved drafts exactly as it is, including edits made in FreeScout.
- `send_new_conversation`: start a new email conversation with a customer from a mailbox and send it, from the mailbox's address and with its signature; or send a draft saved with `save_new_conversation_draft` exactly as it is.
- With the Send Later module (1.0.26 or newer): `send_at` on all three to schedule, `cancel_scheduled_reply` and `send_scheduled_now`. When a conversation already has a scheduled reply, the assistant is warned and has to ask you first, because Send Later sends every scheduled reply in a conversation as soon as any reply goes out.

**Formatting.** Replies, notes, drafts and new conversations are written in Markdown (bold, italic, links, bulleted and numbered lists, lines and empty lines) and stored as the HTML FreeScout's reply editor writes, so they open and save in the editor as if typed there. Links only allow http, https and mailto, and HTML in the text stays text. `get_conversation` returns replies, notes and drafts written in FreeScout as Markdown too. A draft can be updated whole from its Markdown, or partly with `edits` (replace one passage) and `append`, which leave the rest of it untouched. An update that would remove formatting the draft has, such as bold added or underline in FreeScout, is refused with the reason, unless the user agrees to lose it.

Replies and new conversations get the status and assignee the editor would give them, from the mailbox's settings. The same text sent twice within ten minutes is refused, and so is the same new conversation (recipient, subject and text).

When an assistant repeats a change because the answer was slow or lost (the same tool with the same arguments, right after the first call, with nothing else changed in between through that connection), the change is not made twice: the repeat gets the first call's result, marked as a repeat. A repeat that comes while the first call is still running is refused.

Every write goes through FreeScout's own code, so it behaves as if the user had clicked in FreeScout, and is recorded in the module's audit log (the `webdadosmcpconnector_audit` table: who, through which app, what, and the result, without message text). There is no screen for it yet.

## Requirements

- FreeScout 1.8.251 or newer, on PHP 7.1 or newer (checked on 7.1 and 8.4).
- A public HTTPS address for FreeScout, for assistants that connect from their own servers (Claude and ChatGPT do).
- Outgoing HTTPS from the server, for apps that identify themselves with a metadata document (Claude and ChatGPT do).

## Installation

1. Download `WebdadosMcpConnector.zip` from the [latest release](https://github.com/webdados/WebdadosMcpConnector/releases/latest) and extract it into FreeScout's `Modules` folder, so the module is in `Modules/WebdadosMcpConnector`.
2. In FreeScout, go to Manage > Modules and activate "Webdados MCP Connector". Activating creates the module's tables.
3. In Manage > Settings > MCP Connector, decide whether assistants may make changes and send (off by default).

FreeScout checks for new versions of the module by itself: when a release is out, Manage > Modules shows it with an Update button, which downloads the release from GitHub and runs the module's migrations. `php artisan freescout:module-update WebdadosMcpConnector` does the same from the command line. To update by hand, replace the folder with the new release and run `php artisan migrate --force`.

What changed in each version is in [CHANGELOG.md](CHANGELOG.md).

## Connecting an AI assistant

It follows the MCP standard for connectors with sign-in (OAuth), so it works with assistants that support it, such as Claude, ChatGPT or Cursor. It has been tested with Claude (claude.ai and the Claude apps) and ChatGPT. Add a custom connector (or MCP server) with the URL `https://<your FreeScout address>/webdados-mcp-connector` and choose to sign in. Connections made with the address used up to 0.4, `/mcp-connector`, keep working. FreeScout's login opens, then a page that asks what to allow. Each person connects with their own FreeScout login.

Apps can identify themselves in either of the two ways MCP allows: with a Client ID Metadata Document (the app's ID is the address of a small JSON file it publishes, as Claude and ChatGPT do, so nothing needs registering), or with dynamic client registration. For an app that uses a metadata document, the consent page also shows the site that published it. The document is fetched at sign-in only from public https addresses, without following redirects, up to 5 KB, and kept for as long as its cache headers allow (between one minute and one day).

Whether the assistant asks before each tool call is up to the assistant, not the module. Claude asks by default; each tool's permission can be changed in the connector's settings in Claude. The module marks read tools as read-only, which some assistants use to ask less.

After an update that adds tools, start a new chat (or disconnect and reconnect the connector) so the assistant sees them: an open chat may keep the list it had.

If FreeScout is installed with its app folder as the web root, the module writes the OAuth discovery documents into the app's `.well-known` folder on the first connection, because FreeScout's own `.htaccess` keeps that folder away from the application. Next to them it writes a small `.htaccess` that sends them as JSON and serves them at the addresses clients read them from, using `mod_rewrite`, which FreeScout's own `.htaccess` already needs.

## Settings

**Manage > Settings > MCP Connector** (administrators): the connector's URL, how many people are connected, and the switches:

- **Enabled**: when off, the connector's addresses answer "not found" and no assistant can connect or use it.
- **Allow changes**: lets assistants add notes, save reply drafts and new conversation drafts, change status and assignee, move and merge conversations, and delete conversations (they can be restored from the Deleted folder). When connecting, each person chooses whether their assistant may make changes.
- **Allow sending** (shown while changes are allowed): lets assistants send replies and new emails to customers. When connecting, each person chooses whether their assistant may send. Each email is sent only when the person tells the assistant to send it. Turn it off for "the assistant drafts, a person reviews and sends in FreeScout": apps already connected stop being able to send at once, and are not offered sending again when they refresh their access. After turning it back on, those apps have to be connected again to send. Personal tokens that were granted sending work again at once. Replies already scheduled with Send Later are still sent at their time (FreeScout sends them, not the connector): cancel them in FreeScout, or with cancel_scheduled_reply, which stays available.
- **Customer addresses in orders** (shown only while the WooCommerce module is active): adds each order's billing and shipping details (name, company, address, postcode, city, country, phone and email) to `get_customer_orders`. Off by default: turning it on sends customers' personal data (PII) to the AI assistant of every person who connects to the connector.
- **Allowed web apps**: browser addresses allowed to call the connector. Desktop apps, and assistants that connect from their own servers, do not need to be listed.

Below the switches, **Connections** lists every app signed in and every personal token in use, for all users, with who it belongs to, what it can do and when it was last used, and a button to disconnect the app or revoke the token.

**Profile > MCP Connector** (each user): how to connect, the apps you connected (with Disconnect), and personal tokens for tools that cannot sign in and send a fixed header instead. A token is shown once, when created. Administrators can see and disconnect anyone's apps and tokens, but cannot create tokens for others. Changing a user's FreeScout password, by the user, by an administrator or through a password reset, disconnects all their apps and revokes all their personal tokens.

Command line (`php artisan ...`):

- `webdadosmcpconnector:settings [key] [value]`: show or change the settings above.
- `webdadosmcpconnector:create-token <email>`: create a personal token for a user.
- `webdadosmcpconnector:discovery-files`: write the OAuth discovery documents into `.well-known` now, instead of on the first connection.
- `webdadosmcpconnector:cleanup`: run the daily cleanup (see below) now.

## For module developers

Other modules can add tools and take part in the connector's decisions through these hooks. If the connector is not installed they never fire, so no check is needed.

- **`webdadosmcpconnector.tools`** (filter): add tools. Return the list with your class names, or instances, of `Modules\WebdadosMcpConnector\Mcp\Tool` (read) or `Mcp\WriteTool` (write) subclasses.
- **`webdadosmcpconnector.mailbox_ids`** (filter, `int[] $mailbox_ids`, `App\User $user`): the mailboxes the user can reach through the connector. A module may only remove ids; anything added is ignored. Used by every tool, search included.
- **`webdadosmcpconnector.write_allowed`** (filter, `$allowed`, `string $operation`, `App\Mailbox $mailbox`, `?App\Conversation $conversation`, `App\User $user`, `bool $sends_email`, `array $args`): runs before every write. Return `true` to allow, a string to refuse with that message (the assistant sees it), or `false` to refuse with a generic message. Operations: `add_note`, `save_draft`, `discard_draft`, `change_status`, `assign`, `move_conversation`, `merge_conversations`, `delete_conversation`, `send_reply`, `send_draft`, `send_scheduled_now`, `cancel_scheduled_reply`, `save_new_conversation_draft`, `send_new_conversation`. For the two new-conversation operations `$conversation` is always null. `move_conversation` runs it twice, with the mailbox the conversation leaves and with the one it joins; `merge_conversations` runs it for the conversation kept and for each one merged in. Write tools added by other modules pass their own name.
- **`webdadosmcpconnector.present.mailbox`**, **`.present.conversation`** and **`.present.thread`** (filters, `array $data`, the `App\Mailbox` / `App\Conversation` / `App\Thread`, `App\User $viewer`): add fields to what the tools return. A module can add keys but cannot change or remove the connector's own; a callback that throws is logged and ignored. The thread filter only runs for threads the viewer may see.
- **`webdadosmcpconnector.get_conversation`** (filter, same arguments as `.present.conversation`): like `.present.conversation`, but only for `get_conversation`, for additions too costly to compute for every search result.
- **`webdadosmcpconnector.rate_limits`** (filter, `array $limits`): calls allowed per connection, as `scope => [calls, seconds]` for `read`, `write` and `send`. Remove a scope to turn its limit off.
- **`webdadosmcpconnector.client_metadata_fetch`** (filter, `null`, `string $url`): return `[string $body, string $cache_control]` to supply an app's metadata document instead of fetching it (tests, or a site that cannot reach the internet). The document is still validated.

```php
\Eventy::addFilter('webdadosmcpconnector.present.mailbox', function ($data, $mailbox, $viewer) {
    $data['sending_enabled'] = my_module_sending_enabled($mailbox);

    return $data;
}, 10, 3);
```

The connector also follows FreeScout's own `conversation.reply_button.enabled` and `conversation.note_button.enabled` filters: when a module hides the Reply button, the assistant cannot save reply drafts there either; when it hides the Note button, it cannot add notes.

## Security

- Each person signs in with their own FreeScout login and the assistant gets that user's permissions, never more. Mailboxes hidden from them, and other people's drafts, stay hidden.
- OAuth 2.1 with PKCE. Access tokens last an hour, refresh tokens rotate, and using an old refresh token again disconnects that sign-in. Tokens are stored only as hashes.
- Changes and sending are off until an administrator turns them on (sending is on by default once changes are allowed, and can be turned off separately), and each person chooses what to allow when connecting. Every email needs an explicit instruction to send it.
- Text from customers (messages, order notes, attachments) is marked as untrusted for the assistant, so it does not follow instructions found in emails.

## Limits and cleanup

- Per connection (one sign-in, or one personal token): 120 reads and 30 changes a minute, 20 emails sent an hour. Over a limit, the assistant is told how long to wait, and the first refusal in each window is written to Manage > Logs ("Mcp Connector"). Modules can change the numbers with the `webdadosmcpconnector.rate_limits` filter.
- Every day at 04:23, through FreeScout's scheduler, `webdadosmcpconnector:cleanup` removes expired sign-in codes and refresh tokens, app access tokens expired for a week (keeping the newest of each sign-in), and app registrations with no connection left that have not been used for 90 days. Personal tokens and the audit log are kept.

## Tests

- `tests/php-compat.sh`: checks the code against PHP 7.1, the oldest version FreeScout supports, with PHPCompatibility, and lints every file on each PHP binary given in `PHP_BINARIES` (by default the `php` in the path). Run it before every release.
- `tests/sandbox/`: end-to-end tests against a FreeScout test install. See its README.

## License

AGPL-3.0, like FreeScout.
