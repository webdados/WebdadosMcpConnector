<?php

namespace Modules\WebdadosMcpConnector\Support;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Modules\WebdadosMcpConnector\Mcp\ToolError;

/**
 * Shared by the tools that start a new conversation: input checks and the fields FreeScout's
 * New Conversation page posts to ConversationsController::ajax().
 */
class NewConversation
{
    /**
     * Schema properties for the recipient, subject and text of a new conversation.
     */
    public static function properties()
    {
        return [
            'mailbox_id' => ['type' => 'integer', 'description' => 'Mailbox to write from (list_mailboxes). The email goes out from its address, with its signature.'],
            'to'         => ['type' => 'string', 'maxLength' => 191, 'description' => 'The customer\'s email address.'],
            'cc'         => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20],
            'bcc'        => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 20],
            'subject'    => ['type' => 'string', 'maxLength' => 998],
            'text'       => ['type' => 'string', 'maxLength' => 50000, 'description' => DraftBody::MARKDOWN.' No closing or signature: FreeScout adds the mailbox signature.'],
        ];
    }

    /**
     * Checks the fields and returns them cleaned up.
     *
     * @param string|null $current The body of the draft being updated, or null for a new one.
     *
     * @return array to (string), cc, bcc (string[]), subject, body (HTML), length
     *
     * @throws ToolError
     */
    public static function fields(array $args, $current = null)
    {
        $to = trim((string) ($args['to'] ?? ''));
        if ($to === '' || strpos($to, ',') !== false || strpos($to, ';') !== false || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new ToolError('"to" must be one valid email address.');
        }
        $subject = trim((string) ($args['subject'] ?? ''));
        if ($subject === '') {
            throw new ToolError('The subject is empty.');
        }
        list($body, $length) = DraftBody::compose($current, $args);

        return [
            'to'      => mb_strtolower($to),
            'cc'      => self::addresses($args['cc'] ?? [], 'cc'),
            'bcc'     => self::addresses($args['bcc'] ?? [], 'bcc'),
            'subject' => $subject,
            'body'    => $body,
            'length'  => $length,
        ];
    }

    /**
     * Checked, lower-cased and de-duplicated email addresses.
     *
     * @throws ToolError
     */
    public static function addresses(array $list, $field)
    {
        $clean = [];
        foreach ($list as $address) {
            $address = trim((string) $address);
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new ToolError('"'.$field.'" has an invalid email address: '.$address);
            }
            $clean[] = mb_strtolower($address);
        }

        return array_values(array_unique($clean));
    }

    /**
     * Status and assignee the New Conversation page pre-selects, from the mailbox's "Status after
     * replying" and "Assign after replying" settings.
     *
     * @return array [status, user_id]
     */
    public static function defaults(Mailbox $mailbox, User $user)
    {
        $conversation = new Conversation();
        $conversation->mailbox_id = $mailbox->id;
        $conversation->setRelation('mailbox', $mailbox);
        $conversation->status = Conversation::STATUS_ACTIVE;

        return [ReplyDefaults::status($conversation), ReplyDefaults::assignee($conversation, $user)];
    }

    /**
     * The user's own new-conversation draft, with its draft thread.
     *
     * @return array [Conversation, Thread]
     *
     * @throws ToolError
     */
    public static function ownDraft(User $user, $id)
    {
        $conversation = Access::conversation($user, $id, null);
        $thread = $conversation->isDraft()
            ? $conversation->threads()->where('state', Thread::STATE_DRAFT)->where('type', Thread::TYPE_MESSAGE)
                ->where('created_by_user_id', $user->id)->orderBy('id', 'desc')->first()
            : null;
        if (!$thread || !$conversation->isEmail()) {
            throw new ToolError('Not one of your unsent new-conversation drafts. To answer an existing conversation, use save_draft or send_reply.');
        }

        return [$conversation, $thread];
    }
}
