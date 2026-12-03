<?php

namespace Modules\WebdadosMcpConnector\Tools;

use App\Thread;
use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Mcp\WriteTool;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\CoreAjax;
use Modules\WebdadosMcpConnector\Support\DraftBody;
use Modules\WebdadosMcpConnector\Support\Formatting;

class AddNote extends WriteTool
{
    public function name()
    {
        return 'add_note';
    }

    public function title()
    {
        return 'Add an internal note';
    }

    public function description()
    {
        return 'Add an internal note to a conversation. Notes are seen by the team only and are never emailed to the customer. "text" is '.DraftBody::MARKDOWN;
    }

    public function annotations()
    {
        return ['idempotentHint' => false] + parent::annotations();
    }

    public function inputSchema()
    {
        return [
            'type'                 => 'object',
            'properties'           => static::conversationProperties() + [
                'text' => ['type' => 'string', 'maxLength' => 20000],
            ],
            'required'             => ['text'],
            'additionalProperties' => false,
        ];
    }

    public function handle(Context $context, array $args)
    {
        $conversation = Access::conversation($context->user, $args['id'] ?? null, $args['number'] ?? null);
        if (trim($args['text']) === '') {
            throw new ToolError('The note is empty.');
        }
        $this->assertWriteAllowed($context, $conversation, ['length' => mb_strlen($args['text'])]);
        $before = (int) $conversation->threads()->max('id');

        // As the editor posts a note: it keeps the current status and assignee.
        $response = CoreAjax::call($context->user, 'send_reply', [
            'conversation_id' => $conversation->id,
            'mailbox_id'      => $conversation->mailbox_id,
            'type'            => $conversation->type,
            'is_note'         => 1,
            'body'            => Formatting::toHtml($args['text']),
            'status'          => $conversation->status,
            'user_id'         => $conversation->user_id ?: -1,
        ]);
        $ok = CoreAjax::succeeded($response);

        $note = $ok ? $conversation->threads()->where('id', '>', $before)->where('type', Thread::TYPE_NOTE)
            ->where('created_by_user_id', $context->user->id)->orderBy('id', 'desc')->first() : null;
        $message = $ok ? 'Note added.' : ($response['msg'] ?? 'The note was not added.');
        $this->audit($context, $conversation->id, $ok, $message, ['length' => mb_strlen($args['text'])]);
        if (!$ok) {
            throw new ToolError($message);
        }

        return [
            'ok'      => true,
            'note_id' => $note ? $note->id : null,
            'id'      => $conversation->id,
            'number'  => (int) $conversation->number,
            'url'     => $conversation->url(),
        ];
    }
}
