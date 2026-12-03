<?php

namespace Modules\WebdadosMcpConnector\Integrations;

use App\Conversation;
use App\Mailbox;
use App\User;

/**
 * Saved Replies (official FreeScout module): the replies its editor menu offers, their text with
 * the variables filled in, and the mailbox's default template ("auto load"), which the editor
 * puts in an empty reply. Active only while the module is installed and active.
 */
class SavedReplies
{
    const ALIAS = 'savedreplies';
    const MODEL = '\Modules\SavedReplies\Entities\SavedReply';
    const PROVIDER = '\Modules\SavedReplies\Providers\SavedRepliesServiceProvider';

    public static function register()
    {
        \Eventy::addFilter('webdadosmcpconnector.tools', function ($tools) {
            $tools[] = SavedRepliesList::class;
            $tools[] = SavedRepliesGet::class;

            return $tools;
        }, 10, 1);
        \Eventy::addFilter('webdadosmcpconnector.get_conversation', [self::class, 'addReplyTemplate'], 10, 3);
    }

    public static function active()
    {
        return class_exists(self::MODEL) && \App\Module::isActive(self::ALIAS);
    }

    /**
     * The saved replies the reply editor's menu offers in a mailbox, in its order: the mailbox's
     * own, plus global ones from other mailboxes (and their children), as the module's
     * editorDropdown() builds them.
     */
    public static function offered(Mailbox $mailbox)
    {
        $model = self::MODEL;
        $provider = self::PROVIDER;
        $columns = ['id', 'name', 'global', 'parent_saved_reply_id', 'sort_order', 'auto_load', 'attachments', 'mailbox_id'];

        $replies = $model::where('mailbox_id', $mailbox->id)->select($columns)->get();

        $global_mailbox_ids = $model::where('global', true)->pluck('mailbox_id')->reject(function ($id) use ($mailbox) {
            return $id == $mailbox->id;
        });
        if (count($global_mailbox_ids) && method_exists($provider, 'hasGlobalParent')) {
            $others = $model::whereIn('mailbox_id', $global_mailbox_ids)->select($columns)->get();
            $by_id = $others->keyBy('id');
            $others = $others->filter(function ($item) use ($by_id, $provider) {
                return $item->global || ($item->parent_saved_reply_id && $provider::hasGlobalParent($by_id, $item));
            })->map(function ($item) use ($by_id, $provider) {
                // A global reply whose parent is not offered is shown at the top level.
                if ($item->global && $item->parent_saved_reply_id && !$provider::hasGlobalParent($by_id, $item)) {
                    $item->parent_saved_reply_id = 0;
                }

                return $item;
            });
            $replies = $replies->merge($others);
        }

        return $replies->sortBy('sort_order')->values();
    }

    /**
     * Text of a saved reply for a conversation: variables filled in as the editor does, then
     * Markdown, the format the draft and reply tools take.
     */
    public static function text($saved_reply, Mailbox $mailbox, ?Conversation $conversation = null, ?User $user = null)
    {
        $html = \MailHelper::replaceMailVars((string) $saved_reply->text, [
            'conversation' => $conversation,
            'mailbox'      => $mailbox,
            'customer'     => $conversation ? $conversation->customer : null,
            'user'         => $user,
        ], true);
        $html = \Helper::purifyHtml(\Helper::stripDangerousTags($html));

        return \Modules\WebdadosMcpConnector\Support\Formatting::toMarkdown($html);
    }

    /**
     * The mailbox's default template, chosen as the editor chooses it: the mailbox's own
     * "auto load" reply, else a global one.
     */
    public static function defaultTemplate(Mailbox $mailbox)
    {
        $model = self::MODEL;
        $candidates = $model::where('auto_load', 1)->where(function ($query) use ($mailbox) {
            $query->where('mailbox_id', $mailbox->id)->orWhere('global', 1);
        })->get();

        return $candidates->where('mailbox_id', $mailbox->id)->first() ?: $candidates->where('global', 1)->first();
    }

    /**
     * get_conversation: the text the editor would put in an empty reply, so a draft can start
     * from it as a person's would.
     */
    public static function addReplyTemplate($data, $conversation = null, $viewer = null)
    {
        if (!self::active() || !$conversation) {
            return $data;
        }
        try {
            $template = self::defaultTemplate($conversation->mailbox);
            if ($template && trim((string) $template->text) !== '') {
                $data['reply_template'] = [
                    'saved_reply_id' => $template->id,
                    'name'           => $template->name,
                    'text'           => self::text($template, $conversation->mailbox, $conversation, $viewer),
                ];
            }
        } catch (\Throwable $e) {
            \Helper::logException($e, '[Webdados MCP Connector] Saved Replies: ');
        }

        return $data;
    }
}
