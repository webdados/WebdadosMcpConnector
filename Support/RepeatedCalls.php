<?php

namespace Modules\WebdadosMcpConnector\Support;

use Modules\WebdadosMcpConnector\Mcp\Context;

/**
 * Assistants repeat a tool call when an answer is slow or lost on the way back. For a write, the
 * repeat would do it twice: two notes, two drafts. A write that is the connection's previous
 * write again, same tool and same arguments, within a short time, gets the first call's result
 * back instead of running again. Anything else in between (closing, then reopening) breaks the
 * match, so a deliberate change back still happens.
 */
class RepeatedCalls
{
    const SECONDS = 120;

    const NOTICE = 'The same call as a moment ago: this is that call\'s result, nothing was done again.';

    /**
     * @return string Identifies this call: connection, tool and arguments.
     */
    public static function fingerprint(Context $context, $tool, array $args)
    {
        return sha1($context->token->id.'|'.$tool.'|'.json_encode(self::sorted($args)));
    }

    /**
     * The earlier result when this call repeats the connection's previous write, or null.
     */
    public static function previous(Context $context, $fingerprint)
    {
        $last = \Cache::get(self::lastKey($context));
        if (!is_array($last) || ($last['fingerprint'] ?? null) !== $fingerprint
            || time() - (int) ($last['at'] ?? 0) > self::SECONDS || !is_array($last['result'] ?? null)
        ) {
            return null;
        }

        return ['repeated_call' => self::NOTICE] + $last['result'];
    }

    /**
     * Marks the call as running. False when the same call is already running.
     */
    public static function start($fingerprint)
    {
        return \Cache::add(self::runningKey($fingerprint), 1, 1);
    }

    public static function finish(Context $context, $fingerprint, $result = null)
    {
        \Cache::forget(self::runningKey($fingerprint));
        if (is_array($result)) {
            \Cache::put(self::lastKey($context), ['fingerprint' => $fingerprint, 'at' => time(), 'result' => $result], (int) ceil(self::SECONDS / 60));
        } else {
            // A refused call is not a write: the next call, even the same one, runs.
            \Cache::forget(self::lastKey($context));
        }
    }

    protected static function lastKey(Context $context)
    {
        return 'webdadosmcpconnector_last_write_'.$context->token->id;
    }

    protected static function runningKey($fingerprint)
    {
        return 'webdadosmcpconnector_running_'.$fingerprint;
    }

    protected static function sorted($value)
    {
        if (!is_array($value) || !$value) {
            return $value;
        }
        $assoc = array_keys($value) !== range(0, count($value) - 1);
        if ($assoc) {
            ksort($value);
        }

        return array_map([self::class, 'sorted'], $value);
    }
}
