<?php

namespace Modules\WebdadosMcpConnector\Tools;

use App\Conversation;
use App\Thread;
use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Mcp\WriteTool;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\CoreAjax;
use Modules\WebdadosMcpConnector\Support\Present;

/**
 * FreeScout's own Merge: the threads of each conversation merged in move to the one kept, and
 * the emptied conversation goes to its mailbox's Deleted folder. FreeScout cannot undo a merge,
 * so a call without confirm_merge only shows what would happen.
 *
 * FreeScout asks only for view access. Because a merge empties a conversation and deletes it,
 * the connector also asks for permission to change both and to delete the ones merged in.
 */
class MergeConversations extends WriteTool
{
    public function name()
    {
        return 'merge_conversations';
    }

    public function title()
    {
        return 'Merge conversations';
    }

    public function description()
    {
        return 'Merge one or more conversations into another, as FreeScout\'s Merge does: their messages, notes and history move into the conversation given in "into", '
            .'and the emptied conversations go to their mailbox\'s Deleted folder. A merge cannot be undone. '
            .'Call first without confirm_merge: nothing changes, and the result shows the conversations and any warning (different customers or mailboxes). '
            .'Show that to the user, and call again with confirm_merge: true only after they confirm. '
            .'Needs permission to change the conversations and to delete the ones merged in.';
    }

    public function annotations()
    {
        return ['destructiveHint' => true] + parent::annotations();
    }

    public function inputSchema()
    {
        return [
            'type'                 => 'object',
            'properties'           => [
                'into_id'     => ['type' => 'integer', 'description' => 'Internal id of the conversation that is kept.'],
                'into_number' => ['type' => 'integer', 'description' => 'Ticket number of the conversation that is kept.'],
            ] + static::conversationsProperties() + [
                'confirm_merge' => ['type' => 'boolean', 'description' => 'Leave out to see what would be merged. True only after the user has confirmed merging these exact conversations.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function handle(Context $context, array $args)
    {
        $user = $context->user;
        if (isset($args['into_id']) === isset($args['into_number'])) {
            throw new ToolError('Give the conversation to keep in "into_id" or "into_number", not both.');
        }
        $into = Access::conversation($user, $args['into_id'] ?? null, $args['into_number'] ?? null);
        if ($into->state != Conversation::STATE_PUBLISHED) {
            throw new ToolError('Only published conversations can be merged; #'.$into->number.' is not.');
        }
        if (!$user->can('update', $into)) {
            throw new ToolError('You are not allowed to change conversation #'.$into->number.' in FreeScout.');
        }
        $refusal = $this->writeRefusal($context, $this->name(), $into->mailbox, $into, $args);
        if ($refusal !== null) {
            $this->audit($context, $into->id, false, $refusal);

            throw new ToolError($refusal);
        }

        list($sources, $results) = $this->resolveConversations($context, $args);
        $confirmed = ($args['confirm_merge'] ?? false) === true;
        $preview = [];

        foreach ($sources as $source) {
            $item = ['id' => $source->id, 'number' => (int) $source->number];
            if ($source->id == $into->id) {
                $results[] = $item + ['ok' => false, 'message' => 'This is the conversation that is kept.'];
                continue;
            }
            if ($source->state == Conversation::STATE_DELETED && self::mergedInto($source) == $into->id) {
                $results[] = $item + ['ok' => true, 'message' => 'Already merged into #'.$into->number.'.', 'url' => $into->url()];
                continue;
            }
            $refusal = null;
            if ($source->state != Conversation::STATE_PUBLISHED) {
                $refusal = 'Only published conversations can be merged.';
            } elseif (!$user->can('update', $source) || !$user->can('delete', $source)) {
                $refusal = 'You are not allowed to change and delete this conversation in FreeScout.';
            } else {
                $refusal = $this->writeRefusal($context, $this->name(), $source->mailbox, $source, $args);
            }
            if ($refusal !== null) {
                $this->audit($context, $source->id, false, $refusal, ['into' => $into->id]);
                $results[] = $item + ['ok' => false, 'message' => $refusal];
                continue;
            }

            $warnings = [];
            if ((int) $source->customer_id !== (int) $into->customer_id) {
                $warnings[] = 'Different customer from #'.$into->number.'.';
            }
            if ((int) $source->mailbox_id !== (int) $into->mailbox_id) {
                $warnings[] = 'In another mailbox: its messages move to '.$into->mailbox->name.'.';
            }

            if (!$confirmed) {
                $preview[] = Present::conversationSummary($source, $user) + ['warnings' => $warnings];
                continue;
            }

            $response = CoreAjax::call($user, 'conversation_merge', [
                'conversation_id'       => $into->id,
                'merge_conversation_id' => [$source->id],
            ]);
            $ok = CoreAjax::succeeded($response);
            $message = $ok ? 'Merged into #'.$into->number.'.' : ($response['msg'] ?? 'Not merged.');
            $this->audit($context, $source->id, $ok, $message, ['into' => $into->id]);
            $results[] = $item + ['ok' => $ok, 'message' => $message, 'url' => $into->url()];
        }

        if (!$confirmed) {
            return [
                'merged'        => false,
                'message'       => $preview
                    ? 'Nothing merged yet. Show the user these conversations and warnings, and call again with confirm_merge: true only after they confirm. A merge cannot be undone.'
                    : 'Nothing can be merged: see the results.',
                'into'          => Present::conversationSummary($into, $user),
                'conversations' => $preview,
                'results'       => $results,
            ];
        }

        $into->refresh();

        return [
            'merged'  => true,
            'into'    => Present::conversationSummary($into, $user),
            'results' => $results,
        ];
    }

    /**
     * The conversation a merged conversation went into, from the line FreeScout adds to it.
     */
    protected static function mergedInto(Conversation $conversation)
    {
        $line = Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_LINEITEM)
            ->where('action_type', Thread::ACTION_TYPE_MERGED)
            ->orderBy('id', 'desc')
            ->first();

        return $line ? (int) $line->getMeta(Thread::META_MERGED_INTO_CONV) : null;
    }
}
