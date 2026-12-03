<?php

namespace Modules\WebdadosMcpConnector\Tools;

use App\Thread;
use Modules\WebdadosMcpConnector\Integrations\SendLater;
use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\SendTool;
use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\CoreAjax;
use Modules\WebdadosMcpConnector\Support\DraftBody;
use Modules\WebdadosMcpConnector\Support\Formatting;
use Modules\WebdadosMcpConnector\Support\NewConversation;
use Modules\WebdadosMcpConnector\Support\ReplyDefaults;

class SendReply extends SendTool
{
    public function name()
    {
        return 'send_reply';
    }

    public function title()
    {
        return 'Send a reply to the customer';
    }

    public function description()
    {
        return 'Email a reply to the conversation\'s customer, with the conversation\'s CC and BCC unless you give cc or bcc, as the reply editor does. '
            .'Status and assignee follow the mailbox\'s settings. Prefer save_draft unless the user asked to send. "text" is '.DraftBody::MARKDOWN;
    }

    public function inputSchema()
    {
        $properties = static::conversationProperties() + [
            'text'                  => ['type' => 'string', 'maxLength' => 50000],
        ] + SaveDraft::recipientProperties();
        if (SendLater::active()) {
            $properties['acknowledge_scheduled'] = ['type' => 'boolean', 'description' => 'Only after the user chose to go ahead although a scheduled reply is waiting.'];
        }
        if (SendLater::supportsActions()) {
            $properties['send_at'] = ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$', 'description' => 'Schedule instead of sending now: YYYY-MM-DD HH:MM in the user\'s time zone (Send Later).'];
        }

        return [
            'type'                 => 'object',
            'properties'           => $properties + static::confirmProperty(),
            'required'             => ['text', 'confirm_send'],
            'additionalProperties' => false,
        ];
    }

    public function handle(Context $context, array $args)
    {
        $this->assertConfirmed($args);
        $user = $context->user;
        $conversation = Access::conversation($user, $args['id'] ?? null, $args['number'] ?? null);
        if (trim($args['text']) === '') {
            throw new ToolError('The reply is empty.');
        }
        if ($conversation->isDraft()) {
            throw new ToolError('This conversation is an unsent new-conversation draft itself: send it with send_new_conversation and its id.');
        }
        $body = Formatting::toHtml($args['text']);
        $cc = array_key_exists('cc', $args) ? NewConversation::addresses($args['cc'], 'cc') : $conversation->getCcArray();
        $bcc = array_key_exists('bcc', $args) ? NewConversation::addresses($args['bcc'], 'bcc') : $conversation->getBccArray();

        $this->assertWriteAllowed($context, $conversation, ['length' => mb_strlen($args['text'])]);
        $this->assertNotRepeat($context, $conversation, $body);
        $this->assertScheduledAcknowledged($conversation, $args);

        $params = [
            'conversation_id' => $conversation->id,
            'mailbox_id'      => $conversation->mailbox_id,
            'type'            => $conversation->type,
            'body'            => $body,
            'to'              => $conversation->customer_email,
            'cc'              => $cc,
            'bcc'             => $bcc,
            'status'          => ReplyDefaults::status($conversation),
            'user_id'         => ReplyDefaults::assignee($conversation, $user),
        ];
        if (!empty($args['send_at'])) {
            $params['sl_schedule_date'] = SendLater::scheduleParam($args['send_at'], $user);
        }

        return $this->send($context, $conversation, $params, ['length' => mb_strlen($args['text'])]);
    }

    /**
     * Posts the reply through core and reports what happened.
     */
    protected function send(Context $context, \App\Conversation $conversation, array $params, array $details)
    {
        $before = (int) $conversation->threads()->max('id');
        $response = CoreAjax::call($context->user, 'send_reply', $params);
        $ok = CoreAjax::succeeded($response);

        $thread = $conversation->threads()->where('type', Thread::TYPE_MESSAGE)->where('state', Thread::STATE_PUBLISHED)
            ->where('created_by_user_id', $context->user->id)->where(function ($query) use ($before, $params) {
                $query->where('id', '>', $before);
                if (!empty($params['thread_id'])) {
                    $query->orWhere('id', $params['thread_id']);
                }
            })->orderBy('id', 'desc')->first();

        if (!$ok && !$thread) {
            $message = $response['msg'] ?? 'The reply was not sent.';
            $this->audit($context, $conversation->id, false, $message, $details);

            throw new ToolError('Not sent: '.$message);
        }
        if (!$ok) {
            // Core reported a problem, but the reply was saved: say so instead of inviting a retry.
            $message = 'FreeScout saved the reply (thread '.$thread->id.') but reported: '.($response['msg'] ?? 'an error').'. Check the conversation in FreeScout before trying again: it may already have been sent.';
            $this->audit($context, $conversation->id, false, $message, $details + ['thread_id' => $thread->id]);

            return ['ok' => false, 'possibly_sent' => true, 'message' => $message, 'thread_id' => $thread->id, 'url' => $conversation->url()];
        }

        $scheduled = !empty($params['sl_schedule_date']);
        $message = $scheduled
            ? 'Scheduled: Send Later sends it at '.$params['sl_schedule_date'].' ('.($context->user->timezone ?: config('app.timezone')).').'
            : 'Sent: FreeScout emails it to '.$conversation->customer_email.' within a minute (it can still be undone in FreeScout for '.\App\Conversation::UNDO_TIMOUT.' seconds).';
        $this->audit($context, $conversation->id, true, $scheduled ? 'Reply scheduled.' : 'Reply sent.', $details + ['thread_id' => $thread ? $thread->id : null]);

        return [
            'ok'        => true,
            'message'   => $message,
            'thread_id' => $thread ? $thread->id : null,
            // What the reply was sent to, as saved on it.
            'to'        => $thread ? $thread->getToArray() : [$params['to']],
            'cc'        => $thread ? $thread->getCcArray() : $params['cc'],
            'bcc'       => $thread ? $thread->getBccArray() : $params['bcc'],
            'id'        => $conversation->id,
            'number'    => (int) $conversation->number,
            'url'       => $conversation->url(),
        ];
    }
}
