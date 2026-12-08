<?php

namespace Modules\WebdadosMcpConnector\Mcp;

class ToolRegistry
{
    /**
     * The module's own tools. Other modules add theirs through the "webdadosmcpconnector.tools"
     * filter, with a class name or an instance of a Tool subclass.
     *
     * @return string[]
     */
    public static function coreTools()
    {
        return [
            \Modules\WebdadosMcpConnector\Tools\WhoAmI::class,
            \Modules\WebdadosMcpConnector\Tools\ListMailboxes::class,
            \Modules\WebdadosMcpConnector\Tools\SearchConversations::class,
            \Modules\WebdadosMcpConnector\Tools\GetConversation::class,
            \Modules\WebdadosMcpConnector\Tools\GetCustomer::class,
            \Modules\WebdadosMcpConnector\Tools\GetAttachment::class,
            \Modules\WebdadosMcpConnector\Tools\ListUsers::class,
            \Modules\WebdadosMcpConnector\Tools\ChangeStatus::class,
            \Modules\WebdadosMcpConnector\Tools\Assign::class,
            \Modules\WebdadosMcpConnector\Tools\MoveConversation::class,
            \Modules\WebdadosMcpConnector\Tools\MergeConversations::class,
            \Modules\WebdadosMcpConnector\Tools\DeleteConversation::class,
            \Modules\WebdadosMcpConnector\Tools\AddNote::class,
            \Modules\WebdadosMcpConnector\Tools\SaveDraft::class,
            \Modules\WebdadosMcpConnector\Tools\DiscardDraft::class,
            \Modules\WebdadosMcpConnector\Tools\SendReply::class,
            \Modules\WebdadosMcpConnector\Tools\SendDraft::class,
            \Modules\WebdadosMcpConnector\Tools\SaveNewConversationDraft::class,
            \Modules\WebdadosMcpConnector\Tools\SendNewConversation::class,
        ];
    }
}
