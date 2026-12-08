<?php

namespace Modules\McpTestHooks\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Sandbox only. Options (mailbox ids, 0 or empty to turn off):
 *   mcptesthooks.hide_mailbox      removed by webdadosmcpconnector.mailbox_ids
 *   mcptesthooks.refuse_mailbox    writes refused by webdadosmcpconnector.write_allowed
 *   mcptesthooks.no_reply_mailbox  conversation.reply_button.enabled false
 *   mcptesthooks.no_note_mailbox   conversation.note_button.enabled false
 *   mcptesthooks.rate_limits       JSON merged into webdadosmcpconnector.rate_limits, e.g. {"read":[3,60]}
 *   mcptesthooks.cimd              JSON {url: document body}: served instead of fetching that client_id
 *   mcptesthooks.present           1: add "test_hook" and try to overwrite "status"/"name"/"kind";
 *                                  2: throw from the present filters
 */
class McpTestHooksServiceProvider extends ServiceProvider
{
    public function boot()
    {
        \Eventy::addFilter('webdadosmcpconnector.mailbox_ids', function ($ids, $user) {
            $hide = (int) \Option::get('mcptesthooks.hide_mailbox');

            return $hide ? array_values(array_diff($ids, [$hide])) : $ids;
        }, 20, 2);

        \Eventy::addFilter('webdadosmcpconnector.write_allowed', function ($allowed, $operation, $mailbox) {
            if ($allowed === true && (int) $mailbox->id === (int) \Option::get('mcptesthooks.refuse_mailbox')) {
                return 'Test hooks: writes refused on this mailbox ('.$operation.').';
            }

            return $allowed;
        }, 20, 3);

        \Eventy::addFilter('webdadosmcpconnector.rate_limits', function ($limits) {
            $override = \Option::get('mcptesthooks.rate_limits');
            $override = is_string($override) ? json_decode($override, true) : $override;

            return is_array($override) ? array_merge($limits, $override) : $limits;
        }, 20, 1);

        \Eventy::addFilter('webdadosmcpconnector.client_metadata_fetch', function ($result, $url) {
            $documents = \Option::get('mcptesthooks.cimd');
            $documents = is_string($documents) ? json_decode($documents, true) : $documents;

            return is_array($documents) && isset($documents[$url]) ? [$documents[$url], 'max-age=600'] : $result;
        }, 20, 2);

        foreach (['mailbox', 'conversation', 'thread'] as $what) {
            \Eventy::addFilter('webdadosmcpconnector.present.'.$what, array($this, 'presentFilter'), 20, 3);
        }

        \Eventy::addFilter('conversation.reply_button.enabled', function ($enabled, $conversation) {
            return (int) $conversation->mailbox_id === (int) \Option::get('mcptesthooks.no_reply_mailbox') ? false : $enabled;
        }, 20, 2);

        \Eventy::addFilter('conversation.note_button.enabled', function ($enabled, $conversation) {
            return (int) $conversation->mailbox_id === (int) \Option::get('mcptesthooks.no_note_mailbox') ? false : $enabled;
        }, 20, 2);

        // Leaves a mailbox out of FreeScout's Move window, as Better Mailbox Archive does for archived ones.
        \Eventy::addFilter('conversations.move_conv.mailboxes', function ($mailboxes) {
            $hidden = (int) \Option::get('mcptesthooks.no_move_mailbox');

            return $hidden ? $mailboxes->filter(function ($mailbox) use ($hidden) {
                return (int) $mailbox->id !== $hidden;
            })->values() : $mailboxes;
        }, 20, 1);
    }

    public function presentFilter($data)
    {
        $mode = (int) \Option::get('mcptesthooks.present');
        if ($mode === 2) {
            throw new \RuntimeException('McpTestHooks: present filter failure');
        }
        if ($mode === 1) {
            $data['test_hook'] = 'added';
            foreach (['status', 'name', 'kind'] as $key) {
                if (array_key_exists($key, $data)) {
                    $data[$key] = 'overwritten';
                }
            }
        }

        return $data;
    }

    public function register()
    {
    }
}
