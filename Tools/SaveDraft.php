<?php

namespace Modules\WebdadosMcpConnector\Tools;

use App\Thread;
use Modules\WebdadosMcpConnector\Integrations\SavedReplies;
use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Mcp\WriteTool;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\CoreAjax;
use Modules\WebdadosMcpConnector\Support\DraftBody;
use Modules\WebdadosMcpConnector\Support\Formatting;
use Modules\WebdadosMcpConnector\Support\NewConversation;

class SaveDraft extends WriteTool
{
    public function name()
    {
        return 'save_draft';
    }

    public function title()
    {
        return 'Save a reply draft';
    }

    public function description()
    {
        return 'Save a reply to the customer as a draft. It is not sent: a person reviews it in FreeScout and sends it. '
            .'A new draft goes to the conversation\'s customer and its CC/BCC; an updated draft keeps its own recipients, including any changed in FreeScout, unless you give cc or bcc. '
            .'Give draft_id (from save_draft or get_conversation) to update your own draft instead of adding another: either the whole "text", starting from the draft\'s "markdown" in get_conversation so formatting added in FreeScout is kept, '
            .'or "edits" and "append" to change only part of it. '
            .(SavedReplies::active() ? 'When get_conversation returns a reply_template, start the draft from it, as FreeScout\'s editor does. ' : '')
            .'"text" is '.DraftBody::MARKDOWN;
    }

    public function inputSchema()
    {
        return [
            'type'                 => 'object',
            'properties'           => static::conversationProperties() + [
                'text'     => ['type' => 'string', 'maxLength' => 50000],
                'draft_id' => ['type' => 'integer', 'description' => 'Your existing draft in this conversation, to update it.'],
            ] + static::recipientProperties() + DraftBody::updateProperties(),
            'additionalProperties' => false,
        ];
    }

    /**
     * Optional CC and BCC, shared with send_reply.
     */
    public static function recipientProperties()
    {
        return [
            'cc'  => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20, 'description' => 'Replaces the CC. Leave out to keep it as it is.'],
            'bcc' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20, 'description' => 'Replaces the BCC. Leave out to keep it as it is.'],
        ];
    }

    public function handle(Context $context, array $args)
    {
        $user = $context->user;
        $conversation = Access::conversation($user, $args['id'] ?? null, $args['number'] ?? null);
        if ($conversation->isDraft()) {
            throw new ToolError('This conversation is itself an unsent new-conversation draft: update it with save_new_conversation_draft and its id.');
        }

        $draft = null;
        if (!empty($args['draft_id'])) {
            $draft = Thread::find($args['draft_id']);
            if (!$draft || $draft->conversation_id != $conversation->id || $draft->state != Thread::STATE_DRAFT
                || $draft->created_by_user_id != $user->id
            ) {
                throw new ToolError('draft_id is not one of your drafts in this conversation.');
            }
        }
        list($body, $length) = DraftBody::compose($draft ? (string) $draft->body : null, $args);
        $cc = array_key_exists('cc', $args) ? NewConversation::addresses($args['cc'], 'cc') : null;
        $bcc = array_key_exists('bcc', $args) ? NewConversation::addresses($args['bcc'], 'bcc') : null;

        $this->assertWriteAllowed($context, $conversation, ['draft_id' => $args['draft_id'] ?? null]);

        // The editor always posts the recipients: a new draft gets the conversation's, and a draft
        // being updated keeps its own, which may have been changed in FreeScout.
        $to = $draft ? $draft->getToArray() : [];
        $params = [
            'conversation_id' => $conversation->id,
            'mailbox_id'      => $conversation->mailbox_id,
            'type'            => $conversation->type,
            'body'            => $body,
            'to'              => $to ? $to[0] : $conversation->customer_email,
            'cc'              => $cc ?? ($draft ? $draft->getCcArray() : $conversation->getCcArray()),
            'bcc'             => $bcc ?? ($draft ? $draft->getBccArray() : $conversation->getBccArray()),
        ];
        if ($draft) {
            $params['thread_id'] = $draft->id;
        }

        $response = CoreAjax::call($user, 'save_draft', $params);
        $ok = CoreAjax::succeeded($response);
        $message = $ok ? ($draft ? 'Draft updated.' : 'Draft saved.') : ($response['msg'] ?? 'The draft was not saved.');
        $this->audit($context, $conversation->id, $ok, $message, ['length' => $length, 'draft_id' => $response['thread_id'] ?? null]);
        if (!$ok) {
            throw new ToolError($message);
        }

        $saved = Thread::find($response['thread_id'] ?? 0);

        return [
            'ok'       => true,
            'message'  => $message.' Not sent: review and send it in FreeScout.',
            'draft_id' => (int) ($response['thread_id'] ?? 0),
            'to'       => $saved ? $saved->getToArray() : [$params['to']],
            'cc'       => $saved ? $saved->getCcArray() : $params['cc'],
            'bcc'      => $saved ? $saved->getBccArray() : $params['bcc'],
            'markdown' => Formatting::toMarkdown($body),
            'id'       => $conversation->id,
            'number'   => (int) $conversation->number,
            'url'      => $conversation->url(),
        ];
    }
}
