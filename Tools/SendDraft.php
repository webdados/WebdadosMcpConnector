<?php

namespace Modules\WebdadosMcpConnector\Tools;

use App\Thread;
use Modules\WebdadosMcpConnector\Integrations\SendLater;
use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\ReplyDefaults;

/**
 * Sends one of the user's saved reply drafts exactly as it is (text and recipients as saved, so
 * edits made in FreeScout are kept).
 */
class SendDraft extends SendReply
{
    public function name()
    {
        return 'send_draft';
    }

    public function title()
    {
        return 'Send a saved draft';
    }

    public function description()
    {
        return 'Send one of your saved reply drafts to the customer exactly as it is now, including any edits made in FreeScout. Status and assignee follow the mailbox\'s settings.';
    }

    public function inputSchema()
    {
        $properties = [
            'draft_id'              => ['type' => 'integer'],
        ];
        if (SendLater::active()) {
            $properties['acknowledge_scheduled'] = ['type' => 'boolean', 'description' => 'Only after the user chose to go ahead although a scheduled reply is waiting.'];
        }
        if (SendLater::supportsActions()) {
            $properties['send_at'] = ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$', 'description' => 'Schedule instead of sending now: YYYY-MM-DD HH:MM in the user\'s time zone (Send Later).'];
        }

        return [
            'type'                 => 'object',
            'properties'           => $properties + static::confirmProperty(),
            'required'             => ['draft_id', 'confirm_send'],
            'additionalProperties' => false,
        ];
    }

    public function handle(Context $context, array $args)
    {
        $this->assertConfirmed($args);
        $user = $context->user;
        $draft = Thread::find($args['draft_id']);
        if (!$draft || $draft->state != Thread::STATE_DRAFT || $draft->type != Thread::TYPE_MESSAGE || $draft->created_by_user_id != $user->id) {
            throw new ToolError('Not one of your unsent reply drafts.');
        }
        $conversation = Access::conversation($user, $draft->conversation_id, null);
        if ($conversation->isDraft()) {
            throw new ToolError('This draft is a whole new conversation: send it with send_new_conversation and the conversation id ('.$conversation->id.').');
        }
        if (trim(strip_tags((string) $draft->body)) === '') {
            throw new ToolError('The draft is empty.');
        }

        $this->assertWriteAllowed($context, $conversation, ['draft_id' => $draft->id]);
        $this->assertNotRepeat($context, $conversation, $draft->body);
        $this->assertScheduledAcknowledged($conversation, $args);

        $to = $draft->getToArray();
        $params = [
            'conversation_id' => $conversation->id,
            'mailbox_id'      => $conversation->mailbox_id,
            'type'            => $conversation->type,
            'thread_id'       => $draft->id,
            'body'            => $draft->body,
            'to'              => $to ? $to[0] : $conversation->customer_email,
            'cc'              => $draft->getCcArray(),
            'bcc'             => $draft->getBccArray(),
            'status'          => ReplyDefaults::status($conversation),
            'user_id'         => ReplyDefaults::assignee($conversation, $user),
        ];
        if (!empty($args['send_at'])) {
            $params['sl_schedule_date'] = SendLater::scheduleParam($args['send_at'], $user);
        }

        return $this->send($context, $conversation, $params, ['draft_id' => $draft->id]);
    }
}
