<?php

namespace Modules\WebdadosMcpConnector\Tools;

use Modules\WebdadosMcpConnector\Mcp\Context;
use Modules\WebdadosMcpConnector\Mcp\Tool;
use Modules\WebdadosMcpConnector\Support\Access;
use Modules\WebdadosMcpConnector\Support\Present;

class GetConversation extends Tool
{
    public function name()
    {
        return 'get_conversation';
    }

    public function title()
    {
        return 'Read a conversation';
    }

    public function description()
    {
        return 'One conversation with its threads, oldest first: customer messages, agent replies, notes and events. '
            .'Long conversations keep the newest threads; "threads_omitted" says how many older ones were left out. '
            .'Replies, notes and drafts written in FreeScout also have "markdown", with their bold, italic, links and lists (drafts always have it): '
            .'update a draft from its markdown so formatting added in FreeScout is kept. "markdown_omits" lists formatting Markdown cannot show, '
            .'which only "edits" and "append" keep when the draft is updated.';
    }

    public function inputSchema()
    {
        return [
            'type'                 => 'object',
            'properties'           => [
                'id'             => ['type' => 'integer', 'description' => 'Internal conversation id.'],
                'number'         => ['type' => 'integer', 'description' => 'Ticket number as shown in FreeScout.'],
                'max_threads'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'description' => 'Newest threads to include. Default 30.'],
                'include_events' => ['type' => 'boolean', 'description' => 'Include events such as assignments and status changes. Default true.'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function handle(Context $context, array $args)
    {
        $user = $context->user;
        $conversation = Access::conversation($user, $args['id'] ?? null, $args['number'] ?? null);
        $max_threads = $args['max_threads'] ?? 30;
        $include_events = $args['include_events'] ?? true;

        $threads = [];
        foreach ($conversation->threads()->orderBy('created_at')->orderBy('id')->get() as $thread) {
            if (!$include_events && $thread->type == \App\Thread::TYPE_LINEITEM) {
                continue;
            }
            $item = Present::thread($thread, $user, 8000);
            if ($item) {
                $threads[] = $item;
            }
        }

        $omitted = max(0, count($threads) - $max_threads);
        if ($omitted) {
            $threads = array_slice($threads, $omitted);
        }

        // array_merge: the connector's own keys win over anything a module added to the summary.
        // The get_conversation hook runs only here, for additions too costly for every search hit.
        return Present::extend('webdadosmcpconnector.get_conversation', array_merge(Present::conversationSummary($conversation, $context->user), [
            'cc'              => $conversation->getCcArray(),
            'bcc'             => $conversation->getBccArray(),
            'threads_omitted' => $omitted,
            'threads'         => $threads,
            'content_notice'  => Present::UNTRUSTED_NOTICE,
        ]), $conversation, $context->user);
    }
}
