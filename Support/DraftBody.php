<?php

namespace Modules\WebdadosMcpConnector\Support;

use Modules\WebdadosMcpConnector\Mcp\ToolError;

/**
 * The body of a draft being saved: from new text, or by changing part of the draft as it is now,
 * so formatting added in FreeScout's editor is never removed without the model being told.
 */
class DraftBody
{
    const MARKDOWN = 'Markdown: **bold**, *italic*, [text](https://...) links (http, https or mailto), lines starting with "- " or "1. " for lists. '
        .'Each line is a line in the editor, a blank line an empty line. Anything else, HTML included, stays as plain text.';

    /**
     * Schema properties for changing an existing draft.
     */
    public static function updateProperties()
    {
        return [
            'edits'              => [
                'type'        => 'array',
                'maxItems'    => 20,
                'description' => 'Instead of "text", to change an existing draft without touching the rest of it: each edit replaces one passage, '
                    .'given exactly as get_conversation shows it without Markdown marks, inside one line and one style. The replacement is Markdown on one line.',
                'items'       => [
                    'type'                 => 'object',
                    'properties'           => [
                        'find'    => ['type' => 'string', 'maxLength' => 2000],
                        'replace' => ['type' => 'string', 'maxLength' => 5000],
                    ],
                    'required'             => ['find', 'replace'],
                    'additionalProperties' => false,
                ],
            ],
            'append'             => ['type' => 'string', 'maxLength' => 50000, 'description' => 'Instead of "text", Markdown added at the end of an existing draft, after an empty line. Can be combined with edits.'],
            'discard_formatting' => ['type' => 'boolean', 'description' => 'Only when the user agreed: replace a draft with "text" although that removes formatting it has.'],
        ];
    }

    /**
     * @param string|null $current The draft's body now, or null for a new draft.
     *
     * @return array [html, length of the text given]
     *
     * @throws ToolError
     */
    public static function compose($current, array $args)
    {
        $text = isset($args['text']) ? (string) $args['text'] : null;
        $edits = $args['edits'] ?? [];
        $append = isset($args['append']) ? (string) $args['append'] : null;
        $partial = $edits || ($append !== null && trim($append) !== '');

        if ($current === null) {
            if ($partial) {
                throw new ToolError('"edits" and "append" change an existing draft: give its id, or write the whole draft in "text".');
            }
            if ($text === null || trim($text) === '') {
                throw new ToolError('The text is empty.');
            }

            return [Formatting::toHtml($text), mb_strlen($text)];
        }

        if ($partial && $text !== null) {
            throw new ToolError('Give either "text" to replace the whole draft, or "edits" and "append" to change part of it, not both.');
        }

        if (!$partial) {
            if ($text === null || trim($text) === '') {
                throw new ToolError('The text is empty. To change part of the draft, use "edits" or "append".');
            }
            $html = Formatting::toHtml($text);
            if (empty($args['discard_formatting'])) {
                self::assertKeepsFormatting($current, $html);
            }

            return [$html, mb_strlen($text)];
        }

        $html = (string) $current;
        $length = 0;
        foreach ($edits as $edit) {
            $html = Formatting::replacePassage($html, $edit['find'] ?? '', $edit['replace'] ?? '');
            $length += mb_strlen((string) ($edit['replace'] ?? ''));
        }
        if ($append !== null && trim($append) !== '') {
            if (trim(strip_tags($html)) !== '' && !preg_match('/<div><br\s*\/?><\/div>\s*$/i', $html)) {
                $html .= '<div><br></div>';
            }
            $html .= Formatting::toHtml($append);
            $length += mb_strlen($append);
        }

        return [$html, $length];
    }

    /**
     * Refuses a whole new text that would remove formatting the draft has now.
     *
     * @throws ToolError
     */
    protected static function assertKeepsFormatting($current, $html)
    {
        $before = Formatting::inspect($current);
        if ($before['omits']) {
            throw new ToolError('Not saved: this draft has formatting that Markdown cannot carry ('.implode(', ', $before['omits']).'), probably added in FreeScout. '
                .'Rewriting the whole text would remove it. Change only what is needed with "edits" or "append", which keep the rest of the draft as it is, '
                .'or, if the user agrees to lose that formatting, repeat with discard_formatting: true.');
        }
        if ($before['formatted'] && !Formatting::hasFormatting($html)) {
            throw new ToolError('Not saved: this draft has bold, italic, links or lists, and the new text has none, so they would be removed. '
                .'Start from the draft\'s "markdown" in get_conversation and keep its marks, or use "edits" or "append"; '
                .'repeat with discard_formatting: true only if the user wants it as plain text.');
        }
    }
}
