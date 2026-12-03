<?php

namespace Modules\WebdadosMcpConnector\Tools;

use App\Conversation;
use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Mcp\WriteTool;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\CoreAjax;
use Modules\WebdadosMcpConnector\Support\DraftBody;
use Modules\WebdadosMcpConnector\Support\Formatting;
use Modules\WebdadosMcpConnector\Support\NewConversation;

/**
 * Starts a new conversation as a draft, as FreeScout's New Conversation page saves it, for a
 * person to review and send in FreeScout (or with send_new_conversation).
 */
class SaveNewConversationDraft extends WriteTool
{
    public function name()
    {
        return 'save_new_conversation_draft';
    }

    public function title()
    {
        return 'Save a new conversation as a draft';
    }

    public function description()
    {
        return 'Start a new email conversation with a customer from a mailbox, saved as a draft: nothing is sent. '
            .'It appears in the mailbox\'s Drafts folder, where a person reviews and sends it. Give "id" (from an earlier call) to update your own draft instead of starting another: '
            .'fields left out keep what the draft has now, including recipients and text changed in FreeScout. Update the text either whole, starting from the draft\'s "markdown" in get_conversation so formatting added in FreeScout is kept, '
            .'or with "edits" and "append" to change only part of it. To answer a conversation that already exists, use save_draft instead.';
    }

    public function inputSchema()
    {
        return [
            'type'                 => 'object',
            'properties'           => ['id' => ['type' => 'integer', 'description' => 'Your new-conversation draft to update.']] + NewConversation::properties() + DraftBody::updateProperties(),
            'additionalProperties' => false,
        ];
    }

    public function handle(Context $context, array $args)
    {
        $user = $context->user;

        $draft = null;
        if (!empty($args['id'])) {
            list($conversation, $draft) = NewConversation::ownDraft($user, $args['id']);
            $mailbox = $conversation->mailbox;
            if (!empty($args['mailbox_id']) && (int) $args['mailbox_id'] !== (int) $mailbox->id) {
                throw new ToolError('This draft is in another mailbox ('.$mailbox->id.'). Leave mailbox_id out, or start a new draft there.');
            }
            // What is left out keeps the draft's own values, which may have been changed in FreeScout.
            $to = $draft->getToArray();
            $fields = NewConversation::fields($args + [
                'to'      => $to ? $to[0] : '',
                'cc'      => $draft->getCcArray(),
                'bcc'     => $draft->getBccArray(),
                'subject' => (string) $conversation->subject,
            ], (string) $draft->body);
        } else {
            $fields = NewConversation::fields($args);
            if (empty($args['mailbox_id'])) {
                throw new ToolError('Give "mailbox_id" (list_mailboxes).');
            }
            $mailbox = Access::mailbox($user, $args['mailbox_id']);
        }

        $refusal = $this->writeRefusal($context, $this->name(), $mailbox, null, ['id' => $args['id'] ?? null]);
        if ($refusal !== null) {
            $this->audit($context, $draft ? $draft->conversation_id : null, false, $refusal);

            throw new ToolError($refusal);
        }

        list($status) = NewConversation::defaults($mailbox, $user);
        $params = [
            'mailbox_id' => $mailbox->id,
            'is_create'  => 1,
            'type'       => Conversation::TYPE_EMAIL,
            'to'         => [$fields['to']],
            'cc'         => $fields['cc'],
            'bcc'        => $fields['bcc'],
            'subject'    => $fields['subject'],
            'body'       => $fields['body'],
            'status'     => $status,
        ];
        if ($draft) {
            $params['conversation_id'] = $draft->conversation_id;
            $params['thread_id'] = $draft->id;
        }

        $response = CoreAjax::call($user, 'save_draft', $params);
        $ok = CoreAjax::succeeded($response) && !empty($response['conversation_id']);
        $message = $ok ? ($draft ? 'Draft updated.' : 'Draft saved.') : ($response['msg'] ?? 'The draft was not saved.');
        $this->audit($context, $response['conversation_id'] ?? ($draft ? $draft->conversation_id : null), $ok, $message, ['length' => $fields['length'], 'draft_id' => $response['thread_id'] ?? null]);
        if (!$ok) {
            throw new ToolError($message);
        }

        $conversation = Conversation::find($response['conversation_id']);

        return [
            'ok'       => true,
            'message'  => $message.' Not sent: review and send it in FreeScout, or with send_new_conversation when the user asks.',
            'id'       => (int) $conversation->id,
            'number'   => (int) $conversation->number,
            'draft_id' => (int) $response['thread_id'],
            'mailbox'  => ['id' => (int) $mailbox->id, 'name' => $mailbox->name, 'email' => $mailbox->email],
            'to'       => [$fields['to']],
            'cc'       => $fields['cc'],
            'bcc'      => $fields['bcc'],
            'subject'  => $fields['subject'],
            'markdown' => Formatting::toMarkdown($fields['body']),
            'url'      => $conversation->url(),
        ];
    }
}
