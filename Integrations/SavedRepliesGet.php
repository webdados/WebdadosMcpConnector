<?php

namespace Modules\WebdadosMcpConnector\Integrations;

use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\Tool;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Support\Access;

class SavedRepliesGet extends Tool
{
    public function name()
    {
        return 'get_saved_reply';
    }

    public function title()
    {
        return 'Read a saved reply';
    }

    public function description()
    {
        return 'The text of a saved reply, as Markdown. With a conversation (id or number), its variables (customer name and so on) are filled in for that conversation; otherwise give mailbox_id.';
    }

    public function inputSchema()
    {
        return [
            'type'                 => 'object',
            'properties'           => [
                'saved_reply_id' => ['type' => 'integer'],
                'id'             => ['type' => 'integer', 'description' => 'Conversation id.'],
                'number'         => ['type' => 'integer', 'description' => 'Ticket number.'],
                'mailbox_id'     => ['type' => 'integer', 'description' => 'Without a conversation: the mailbox whose replies to use.'],
            ],
            'required'             => ['saved_reply_id'],
            'additionalProperties' => false,
        ];
    }

    public function isAvailable(Context $context)
    {
        return parent::isAvailable($context) && SavedReplies::active();
    }

    public function handle(Context $context, array $args)
    {
        $conversation = null;
        if (isset($args['id']) || isset($args['number'])) {
            $conversation = Access::conversation($context->user, $args['id'] ?? null, $args['number'] ?? null);
            $mailbox = $conversation->mailbox;
        } elseif (isset($args['mailbox_id'])) {
            $mailbox = Access::mailbox($context->user, $args['mailbox_id']);
        } else {
            throw new ToolError('Give a conversation ("id" or "number") or "mailbox_id".');
        }

        // Only replies the editor offers in that mailbox.
        $reply = SavedReplies::offered($mailbox)->firstWhere('id', $args['saved_reply_id']);
        if (!$reply) {
            throw new ToolError('Saved reply not found in this mailbox.');
        }
        $model = SavedReplies::MODEL;
        $reply = $model::find($reply->id);

        $result = [
            'saved_reply_id' => $reply->id,
            'name'           => (string) $reply->name,
            'text'           => SavedReplies::text($reply, $mailbox, $conversation, $context->user),
        ];
        // Names only: reading must not copy the files, as the editor's insert does.
        $attachments = method_exists($reply, 'getAttachments') ? $reply->getAttachments() : [];
        if (count($attachments)) {
            $result['attachments'] = collect($attachments)->map(function ($attachment) {
                return ['file_name' => $attachment->file_name, 'size' => (int) $attachment->size];
            })->values()->all();
        }

        return $result;
    }
}
