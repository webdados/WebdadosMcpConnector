<?php

namespace Modules\WebdadosMcpConnector\Mcp;

use App\Thread;
use Modules\WebdadosMcpConnector\Auth\Tokens;
use Modules\WebdadosMcpConnector\Support\Settings;

/**
 * A tool that emails customers. Offered only when an administrator allows sending and the person
 * granted the send scope when connecting. Every call must carry confirm_send: true.
 */
abstract class SendTool extends WriteTool
{
    /** Same text, same user, same conversation within this many minutes: refused as a repeat. */
    const REPEAT_MINUTES = 10;

    public function scope()
    {
        return Tokens::SCOPE_SEND;
    }

    public function isAvailable(Context $context)
    {
        return Settings::sendingEnabled() && $context->hasScope($this->scope());
    }

    public function annotations()
    {
        return [
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => false,
            'openWorldHint'   => true,
        ];
    }

    protected static function confirmProperty()
    {
        return ['confirm_send' => ['type' => 'boolean', 'description' => 'Must be true: set it only after the user has asked to send this exact message.']];
    }

    /**
     * @throws ToolError
     */
    protected function assertConfirmed(array $args)
    {
        if (($args['confirm_send'] ?? false) !== true) {
            throw new ToolError('Not sent: confirm_send must be true. Show the user the message and the recipients, and send only when they ask you to.');
        }
    }

    /**
     * Refuses the same text sent by the same user to the same conversation moments ago, so a
     * retried call does not email the customer twice.
     *
     * @throws ToolError
     */
    protected function assertNotRepeat(Context $context, \App\Conversation $conversation, $body)
    {
        $recent = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->where('state', Thread::STATE_PUBLISHED)
            ->where('created_by_user_id', $context->user->id)->where('created_at', '>', now()->subMinutes(self::REPEAT_MINUTES))
            ->orderBy('id', 'desc')->get();
        foreach ($recent as $thread) {
            if (trim(strip_tags((string) $thread->body)) === trim(strip_tags((string) $body))) {
                throw new ToolError('Not sent: you sent this same message to this conversation a few minutes ago (thread '.$thread->id.'). If it really has to go again, change the text.');
            }
        }
    }

    /**
     * The scheduled-reply warning, when Send Later has one waiting in this conversation.
     *
     * @throws ToolError
     */
    protected function assertScheduledAcknowledged(\App\Conversation $conversation, array $args, $excluding_thread_id = null)
    {
        $waiting = \Modules\WebdadosMcpConnector\Integrations\SendLater::scheduledReplies($conversation, $excluding_thread_id);
        if (!$waiting || !empty($args['acknowledge_scheduled'])) {
            return;
        }
        $list = implode('; ', array_map(function ($item) {
            return 'thread '.$item['thread_id'].' scheduled for '.$item['scheduled_for'];
        }, $waiting));

        throw new ToolError('Not sent yet. This conversation already has a reply scheduled to go out later ('.$list.'). '
            .'Send Later sends every scheduled reply in a conversation as soon as any reply goes out: sending now sends that one immediately too, '
            .'and scheduling this one makes both go out at the earlier time. Ask the user which they want: cancel the scheduled reply first '
            .(\Modules\WebdadosMcpConnector\Integrations\SendLater::supportsActions() ? '(cancel_scheduled_reply)' : '(with Cancel on that reply in FreeScout)')
            .', or go ahead anyway by repeating this call with acknowledge_scheduled: true.');
    }
}
