<?php

namespace Modules\WebdadosMcpConnector\Tools;

use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Mcp\WriteTool;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\CoreAjax;
use Modules\WebdadosMcpConnector\Support\Present;

/**
 * FreeScout's own Move. The target must be a mailbox FreeScout's Move window offers this user:
 * one they can see, after other modules' filters (an archived mailbox, for one, is not offered).
 */
class MoveConversation extends WriteTool
{
    public function name()
    {
        return 'move_conversation';
    }

    public function title()
    {
        return 'Move conversations';
    }

    public function description()
    {
        return 'Move one or more conversations to another mailbox (mailbox_id from list_mailboxes), as FreeScout\'s Move does. '
            .'Only mailboxes you can see in FreeScout\'s Move window are accepted. If the assignee has no access to the target mailbox, FreeScout unassigns the conversation. '
            .'Nothing is emailed to customers. Each conversation gets its own result.';
    }

    public function inputSchema()
    {
        return [
            'type'                 => 'object',
            'properties'           => static::conversationsProperties() + [
                'mailbox_id' => ['type' => 'integer', 'description' => 'The mailbox to move them to.'],
            ],
            'required'             => ['mailbox_id'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Mailboxes FreeScout's Move window lists for this user, within what the connector reaches.
     *
     * @return int[]
     */
    public static function targetMailboxIds(\App\User $user)
    {
        $offered = \Eventy::filter('conversations.move_conv.mailboxes', $user->mailboxesCanView());
        $ids = [];
        foreach ($offered ?: [] as $mailbox) {
            $ids[] = (int) (is_object($mailbox) ? $mailbox->id : $mailbox);
        }

        return array_values(array_intersect($ids, Access::mailboxIds($user)));
    }

    public function handle(Context $context, array $args)
    {
        $target = Access::mailbox($context->user, $args['mailbox_id']);
        if (!in_array((int) $target->id, self::targetMailboxIds($context->user), true)) {
            throw new ToolError('Conversations cannot be moved to this mailbox; FreeScout does not offer it in Move either.');
        }

        list($conversations, $results) = $this->resolveConversations($context, $args);

        foreach ($conversations as $conversation) {
            $item = ['id' => $conversation->id, 'number' => (int) $conversation->number];
            if ((int) $conversation->mailbox_id === (int) $target->id) {
                $results[] = $item + ['ok' => true, 'message' => 'Already in that mailbox.', 'url' => $conversation->url()];
                continue;
            }
            // The rules of both mailboxes apply: the one it leaves and the one it joins.
            $refusal = $this->writeRefusal($context, $this->name(), $conversation->mailbox, $conversation, $args);
            if ($refusal === null) {
                $refusal = $this->writeRefusal($context, $this->name(), $target, $conversation, $args);
            }
            if ($refusal === null && $conversation->state != \App\Conversation::STATE_PUBLISHED) {
                $refusal = 'Only published conversations can be moved.';
            }
            if ($refusal !== null) {
                $this->audit($context, $conversation->id, false, $refusal);
                $results[] = $item + ['ok' => false, 'message' => $refusal];
                continue;
            }
            $from = $conversation->mailbox_id;
            $response = CoreAjax::call($context->user, 'conversation_move', [
                'conversation_id' => $conversation->id,
                'mailbox_id'      => $target->id,
            ]);
            $ok = CoreAjax::succeeded($response);
            $message = $ok ? 'Moved.' : ($response['msg'] ?? 'Not moved.');
            $this->audit($context, $conversation->id, $ok, $message, ['from_mailbox_id' => (int) $from, 'mailbox_id' => (int) $target->id]);
            $conversation->refresh();
            $results[] = $item + [
                'ok'       => $ok,
                'message'  => $message,
                'mailbox'  => Present::mailbox($conversation->mailbox),
                'assignee' => $conversation->user_id ? Present::user($conversation->user) : null,
                'url'      => $conversation->url(),
            ];
        }

        return ['results' => $results];
    }
}
