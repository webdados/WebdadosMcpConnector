# Changelog

## 0.6 - 2026-12-17

* New "Allow sending" switch in Manage > Settings > MCP Connector, shown while changes are allowed, so an administrator can let assistants draft and change while only people send emails from FreeScout. It is on by default, so nothing changes until you turn it off. When it is off, connected apps cannot send at once and are not offered sending again. Replies already scheduled with Send Later are still sent at their time, so cancel them in FreeScout if they should not go out
* The list of connections shows what each app or token can do now, not what it was granted when it connected

## 0.5 - 2026-12-08

* The assistant can move conversations to another mailbox, as FreeScout's Move does, but only to the mailboxes FreeScout's Move window offers the person (never an archived mailbox, with Better Mailbox Archive)
* The assistant can merge conversations, as FreeScout's Merge does. It first shows which conversations will be merged, with a warning when the customers or the mailboxes differ, and merges only after you confirm. A merge cannot be undone, so it needs permission to delete the conversations merged in
* Administrators see every connection in Manage > Settings > MCP Connector, for all users: each app signed in and each personal token, who it belongs to, what it can do and when it was last used, and can disconnect or revoke any of them from there
* Changing a user's FreeScout password disconnects all their apps and revokes all their personal tokens, whether the user, an administrator or a password reset changes it
* The assistant can read every message of a very long conversation, page by page, instead of only the newest 200
* When an assistant repeats a change because the answer was slow or lost, the change is no longer made twice: the repeat gets the first result back
* The connector's address is now `https://<your FreeScout address>/webdados-mcp-connector`, so it can never clash with another MCP module installed in the same FreeScout. Connections made with the old `/mcp-connector` address keep working, with nothing to change in the assistant

## 0.4 - 2026-12-03

* Replies, notes, drafts and new conversations written by the assistant can have bold, italic, links and bulleted or numbered lists, saved exactly as FreeScout's reply editor saves them, so a draft opens and can be edited in FreeScout as if it had been typed there
* The assistant reads replies, notes and drafts with their formatting, and saved replies too, so it can start from a template or update a draft without losing bold, lists or links
* When updating a draft, the assistant can change one passage or add text at the end, leaving the rest as it is, and it no longer removes formatting added in FreeScout without saying so: it asks first
* ChatGPT can connect with its own sign-in, with no registration step, as Claude does
* The assistant can set the CC and BCC of drafts and replies when you ask it to
* New setting, off by default: an administrator can let the assistant read the billing and shipping addresses, phone numbers and emails of WooCommerce orders. The settings page warns that this sends customers' personal data to the AI assistant of everyone who connects
* The sign-in page and the settings page now say that allowing changes also lets the assistant delete conversations and start new ones, and that sending includes new conversations
* Updating a draft no longer clears the CC and BCC added to it in FreeScout

## 0.3 - 2026-12-01

* The assistant can start a new conversation with a customer from a mailbox: save it as a draft for you to review in FreeScout, or send it when you tell it to, from the mailbox's address and with its signature

## 0.2 - 2026-11-23

* The assistant can delete conversations, for example to clear spam out of a mailbox, when you confirm which ones. They go to the mailbox's Deleted folder, as with FreeScout's Delete, and can be restored from there. Only people allowed to delete conversations in FreeScout can do it

## 0.1 - 2026-11-17

First version.

* Connect AI assistants to FreeScout (Claude, ChatGPT, Cursor or any other app that supports MCP connectors): add the connector and sign in with your FreeScout login. Each person connects as their own user and keeps their own permissions
* The assistant can read mailboxes and their folder counts, search conversations, read a conversation with its messages, notes and history, read a customer and their latest conversations, open attachments (images and text files), and see who can be assigned
* When an administrator allows changes and sending, and the person allows changes when connecting, the assistant can change the status of conversations, assign them, add internal notes, and save or discard reply drafts. Drafts are never sent: a person reviews and sends them in FreeScout
* When the person also allows sending when connecting, and tells the assistant to send each email, it can send replies to customers, or send a draft saved earlier exactly as it is. Replies get the same recipients, status and assignee as from the reply editor, and the same text is not sent twice within ten minutes
* Apps can connect with a Client ID Metadata Document, as Claude does, with no registration step, or with dynamic registration. The sign-in page shows which site published the app
* Text written by customers is marked as untrusted, so the assistant does not follow instructions found in emails
* Every change made by an assistant is recorded, with who made it and through which app
* Limits per connection, so a runaway assistant or a leaked token can only do so much: 120 reads and 30 changes a minute, and 20 emails an hour. Reaching a limit is recorded in Manage > Logs
* Settings page under Manage > Settings > MCP Connector, to turn the connector, and changes and sending, on or off
* MCP Connector page in each user's profile: how to connect, the apps they connected with a button to disconnect each one, and personal tokens for tools that cannot sign in, shown once when created. Administrators can disconnect anyone's apps and tokens
* Works with Send Later: replies scheduled for later are shown as scheduled, with their date, not as sent. The assistant can schedule a reply, cancel a scheduled reply, or send it now, and when a conversation already has a scheduled reply it warns you first, because sending any reply also sends the scheduled one
* Works with WooCommerce: the assistant can look up a customer's recent orders in the store linked to the mailbox, the same list as the conversation sidebar, with status, total, items, shipping method and a link to the order. Addresses and phone numbers are not included
* Works with Saved Replies: the assistant can list and read the saved replies offered in a mailbox's editor, with the customer's name and other details filled in, and starts reply drafts from the mailbox's default template, as the editor does
* Works with Better Mailbox Archive: hidden and archived mailboxes, and the sending switch, are respected
* Expired sign-ins, and app registrations unused for 90 days, are removed daily
