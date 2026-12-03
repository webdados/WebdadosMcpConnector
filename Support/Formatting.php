<?php

namespace Modules\WebdadosMcpConnector\Support;

use Modules\WebdadosMcpConnector\Mcp\ToolError;

/**
 * Converts between the Markdown the tools take and return, and the HTML FreeScout's reply and note
 * editor (Summernote, with FreeScout's own toolbar) writes.
 *
 * What the editor writes, checked by typing in it: one <div> per line, <div><br></div> for an
 * empty line, <br> for Shift+Enter, <b>, <i>, <u>, <ul>/<ol> with <li>, and <a href> links. Text is
 * escaped as &amp; &lt; &gt; with quotes kept as they are. When a draft is opened again, FreeScout
 * purifies it before the editor loads it, which removes target="_blank" from links: so links are
 * written without it, and HTML written here opens and saves in the editor without any change.
 *
 * The Markdown understood is the part of it that maps to the editor's toolbar: paragraphs and line
 * breaks, **bold**, *italic* (or _italic_), [links](https://...), and "- " or "1. " lists. Links
 * only allow http, https and mailto. Anything else, raw HTML included, is kept as plain text.
 */
class Formatting
{
    const LINK_SCHEMES = '/^(https?:\/\/|mailto:)/i';

    /** Elements that carry nothing Markdown loses. */
    const TRANSPARENT = ['span', 'font', 'body', 'html', 'tbody', 'thead', 'tfoot'];

    // ------------------------------------------------------------------------------------------
    // Markdown to the editor's HTML.
    // ------------------------------------------------------------------------------------------

    /**
     * @param string $markdown
     *
     * @return string HTML as the editor writes it.
     */
    public static function toHtml($markdown)
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $markdown);
        $text = trim($text, "\n");
        $lines = explode("\n", $text);

        $html = '';
        $list = null; // ['ul'|'ol', items[]]
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = rtrim($lines[$i]);
            $item = self::listItem($line);

            if ($item) {
                if ($list && $list[0] !== $item[0]) {
                    $html .= self::closeList($list);
                    $list = null;
                }
                if (!$list) {
                    $list = [$item[0], []];
                }
                $list[1][] = self::inline($item[1]);
                continue;
            }
            // An indented line right after a list item continues that item (Shift+Enter).
            if ($list && $line !== '' && preg_match('/^( {2,}|\t)\S/', $line)) {
                $last = count($list[1]) - 1;
                $list[1][$last] .= '<br>'.self::inline(trim($line));
                continue;
            }
            if ($list) {
                $html .= self::closeList($list);
                $list = null;
            }
            $html .= trim($line) === '' ? '<div><br></div>' : '<div>'.self::inline(self::unindent($line)).'</div>';
        }
        if ($list) {
            $html .= self::closeList($list);
        }

        return $html;
    }

    /**
     * Inline Markdown only (no lines or lists), for a passage replaced inside an existing body.
     */
    public static function inlineHtml($markdown)
    {
        return self::inline((string) $markdown);
    }

    protected static function unindent($line)
    {
        // Leading spaces show nothing in the editor; up to three are ignored as in Markdown.
        return preg_replace('/^ {1,3}(?=\S)/', '', $line);
    }

    /**
     * @return array|null [list tag, item text]
     */
    protected static function listItem($line)
    {
        if (preg_match('/^ {0,3}[-*+] +(\S.*)$/', $line, $m)) {
            return ['ul', $m[1]];
        }
        if (preg_match('/^ {0,3}\d{1,9}[.)] +(\S.*)$/', $line, $m)) {
            return ['ol', $m[1]];
        }

        return null;
    }

    protected static function closeList(array $list)
    {
        return '<'.$list[0].'><li>'.implode('</li><li>', $list[1]).'</li></'.$list[0].'>';
    }

    protected static function escape($text)
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Inline Markdown to HTML: escapes, links, bold and italic. Anything not recognised is text.
     */
    protected static function inline($text)
    {
        $out = '';
        $buffer = '';
        $length = strlen($text);
        $i = 0;
        while ($i < $length) {
            $char = $text[$i];

            if ($char === '\\' && $i + 1 < $length && strpos('\\`*_{}[]()#+-.!<>|~"\'', $text[$i + 1]) !== false) {
                $buffer .= $text[$i + 1];
                $i += 2;
                continue;
            }

            if ($char === '[') {
                $link = self::link($text, $i);
                if ($link) {
                    $out .= self::escape($buffer).'<a href="'.htmlspecialchars($link['url'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'">'.self::inline($link['label']).'</a>';
                    $buffer = '';
                    $i = $link['end'];
                    continue;
                }
            }

            if ($char === '*' || $char === '_') {
                $emphasis = self::emphasis($text, $i);
                if ($emphasis) {
                    $inner = self::inline($emphasis['inner']);
                    if ($emphasis['size'] === 3) {
                        $inner = '<b><i>'.$inner.'</i></b>';
                    } elseif ($emphasis['size'] === 2) {
                        $inner = '<b>'.$inner.'</b>';
                    } else {
                        $inner = '<i>'.$inner.'</i>';
                    }
                    $out .= self::escape($buffer).$inner;
                    $buffer = '';
                    $i = $emphasis['end'];
                    continue;
                }
                // Not emphasis: the whole run of marks is text.
                $run = strspn($text, $char, $i);
                $buffer .= substr($text, $i, $run);
                $i += $run;
                continue;
            }

            $buffer .= $char;
            $i++;
        }

        return $out.self::escape($buffer);
    }

    /**
     * [label](url) starting at $start, with an allowed scheme.
     *
     * @return array|null label, url, end
     */
    protected static function link($text, $start)
    {
        $depth = 0;
        $length = strlen($text);
        for ($j = $start; $j < $length; $j++) {
            if ($text[$j] === '\\') {
                $j++;
                continue;
            }
            if ($text[$j] === '[') {
                $depth++;
            } elseif ($text[$j] === ']') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
        }
        if ($j >= $length - 1 || $text[$j + 1] !== '(') {
            return null;
        }
        $label = substr($text, $start + 1, $j - $start - 1);
        if (!preg_match('/\G\(\s*(<[^<>\n]+>|(?:[^\s()]|\([^\s()]*\))+)\s*\)/', $text, $m, 0, $j + 1)) {
            return null;
        }
        $url = $m[1];
        if ($url[0] === '<') {
            $url = substr($url, 1, -1);
        }
        $url = trim($url);
        if (trim($label) === '' || !preg_match(self::LINK_SCHEMES, $url) || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return null;
        }

        return ['label' => $label, 'url' => $url, 'end' => $j + 1 + strlen($m[0])];
    }

    /**
     * Emphasis opened by the run of * or _ at $start: the inner text and where it ends.
     *
     * @return array|null size (1 italic, 2 bold, 3 both), inner, end
     */
    protected static function emphasis($text, $start)
    {
        $mark = $text[$start];
        $run = strspn($text, $mark, $start);
        $length = strlen($text);
        $before = $start > 0 ? $text[$start - 1] : ' ';
        $after = $start + $run < $length ? $text[$start + $run] : ' ';

        // An opener is followed by a character that is not a space, and "_" never opens inside
        // a word (snake_case, email addresses).
        if (ctype_space($after) || ($mark === '_' && self::isWordChar($before))) {
            return null;
        }

        for ($size = min($run, 3); $size >= 1; $size--) {
            $from = $start + $size;
            $j = $from;
            while ($j < $length) {
                if ($text[$j] === '\\') {
                    $j += 2;
                    continue;
                }
                if ($text[$j] !== $mark) {
                    $j++;
                    continue;
                }
                $closing = strspn($text, $mark, $j);
                $prev = $text[$j - 1];
                $next = $j + $closing < $length ? $text[$j + $closing] : ' ';
                // The closer takes the last marks of its run, so "**a _b_**" and "**a *b***" close both.
                $inner = substr($text, $from, $j + $closing - $size - $from);
                if ($closing >= $size && !ctype_space($prev) && !($mark === '_' && self::isWordChar($next))
                    && trim($inner) !== '' && !ctype_space($inner[0])
                ) {
                    return ['size' => $size, 'inner' => $inner, 'end' => $j + $closing];
                }
                $j += $closing;
            }
        }

        return null;
    }

    protected static function isWordChar($char)
    {
        return ctype_alnum($char) || ord($char) >= 0x80;
    }

    // ------------------------------------------------------------------------------------------
    // HTML to Markdown.
    // ------------------------------------------------------------------------------------------

    /**
     * The body as Markdown, and what in it Markdown cannot carry (underline, images, colours...),
     * which would be lost if the body were rewritten from that Markdown.
     *
     * @param string $html
     *
     * @return array markdown (string), omits (string[]), formatted (bool: bold, italic, links or lists)
     */
    public static function inspect($html)
    {
        $state = (object) ['lines' => [], 'line' => '', 'omits' => [], 'formatted' => false, 'pending_blank' => false];
        $root = self::parse($html);
        if ($root) {
            self::blocks($root, $state);
        }
        self::flush($state);

        $lines = $state->lines;
        while ($lines && trim(end($lines)) === '') {
            array_pop($lines);
        }
        while ($lines && trim(reset($lines)) === '') {
            array_shift($lines);
        }
        $omits = array_values(array_unique($state->omits));
        sort($omits);

        return ['markdown' => implode("\n", $lines), 'omits' => $omits, 'formatted' => $state->formatted];
    }

    public static function toMarkdown($html)
    {
        $result = self::inspect($html);

        return $result['markdown'];
    }

    /**
     * Whether HTML has bold, italic, underline, links, lists or anything else beyond lines of text.
     */
    public static function hasFormatting($html)
    {
        $result = self::inspect($html);

        return $result['formatted'] || $result['omits'];
    }

    /**
     * @return \DOMElement|null
     */
    protected static function parse($html)
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return null;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><html><body><div id="wmc-root">'.$html.'</div></body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document->getElementById('wmc-root');
    }

    protected static function flush($state)
    {
        if ($state->line === '') {
            return;
        }
        foreach (explode("\n", $state->line) as $line) {
            if ($state->pending_blank && $state->lines && end($state->lines) !== '') {
                $state->lines[] = '';
            }
            $state->pending_blank = false;
            $state->lines[] = self::tidyLine($line);
        }
        $state->line = '';
    }

    protected static function tidyLine($line)
    {
        // Spaces at the start or end of a line show nothing in the editor.
        $line = trim(str_replace("\xC2\xA0", ' ', $line));
        // A line that would read as a list item is escaped.
        return preg_replace('/^([-*+])(?= )|^(\d{1,9})([.)])(?= )/', '$2\\\\$1$3', $line);
    }

    /**
     * Block content: each block element starts a new line.
     */
    protected static function blocks(\DOMNode $node, $state)
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                if (trim(str_replace("\xC2\xA0", ' ', $child->nodeValue)) !== '' || $state->line !== '') {
                    $state->line .= self::escapeText($child->nodeValue);
                }
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->nodeName);
            self::checkAttributes($child, $state);

            switch ($tag) {
                case 'div':
                case 'p':
                case 'center':
                    self::flush($state);
                    if ($tag === 'p' && $state->lines) {
                        // Paragraphs are apart, as an empty line.
                        $state->pending_blank = true;
                    }
                    if ($tag === 'center') {
                        $state->omits[] = 'alignment';
                    }
                    if (self::isEmptyLine($child)) {
                        $state->lines[] = '';
                        $state->pending_blank = false;
                    } else {
                        self::blocks($child, $state);
                        self::flush($state);
                    }
                    if ($tag === 'p') {
                        $state->pending_blank = true;
                    }
                    break;

                case 'br':
                    if ($state->line === '') {
                        $state->lines[] = '';
                    }
                    self::flush($state);
                    break;

                case 'ul':
                case 'ol':
                    self::flush($state);
                    self::listBlock($child, $state, $tag);
                    break;

                case 'li':
                    // A list item outside a list.
                    self::flush($state);
                    self::listBlock($child->parentNode, $state, 'ul', [$child]);
                    break;

                case 'blockquote':
                case 'pre':
                case 'h1':
                case 'h2':
                case 'h3':
                case 'h4':
                case 'h5':
                case 'h6':
                case 'table':
                case 'tr':
                case 'td':
                case 'th':
                case 'dl':
                case 'dt':
                case 'dd':
                case 'hr':
                case 'section':
                case 'article':
                case 'header':
                case 'footer':
                case 'address':
                case 'figure':
                    self::flush($state);
                    $state->omits[] = in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6']) ? 'headings'
                        : (in_array($tag, ['table', 'tr', 'td', 'th']) ? 'tables'
                        : (in_array($tag, ['blockquote']) ? 'quotes' : ($tag === 'pre' ? 'code' : 'other layout')));
                    self::blocks($child, $state);
                    self::flush($state);
                    break;

                default:
                    $state->line .= self::inlineMarkdown($child, $state);
            }
        }
    }

    protected static function isEmptyLine(\DOMElement $element)
    {
        if (trim(str_replace("\xC2\xA0", ' ', $element->textContent)) !== '') {
            return false;
        }
        foreach ($element->getElementsByTagName('*') as $descendant) {
            if (!in_array(strtolower($descendant->nodeName), ['br', 'b', 'strong', 'i', 'em', 'u', 'span', 'font'])) {
                return false;
            }
        }

        return true;
    }

    protected static function listBlock(\DOMNode $list, $state, $tag, $only = null)
    {
        $state->formatted = true;
        $number = 0;
        $items = $only ?: iterator_to_array($list->childNodes);
        foreach ($items as $item) {
            if ($item instanceof \DOMText) {
                if (trim($item->nodeValue) !== '') {
                    $state->lines[] = self::escapeText(trim($item->nodeValue));
                }
                continue;
            }
            if (!$item instanceof \DOMElement) {
                continue;
            }
            if (in_array(strtolower($item->nodeName), ['ul', 'ol'])) {
                $state->omits[] = 'nested lists';
                self::listBlock($item, $state, strtolower($item->nodeName));
                continue;
            }
            self::checkAttributes($item, $state);
            if ($item->getElementsByTagName('ul')->length || $item->getElementsByTagName('ol')->length) {
                $state->omits[] = 'nested lists';
            }
            $number++;
            $marker = $tag === 'ol' ? $number.'. ' : '- ';
            // The item's own lines: <br> and blocks inside it continue the item, indented.
            $inner = (object) ['lines' => [], 'line' => '', 'omits' => [], 'formatted' => false, 'pending_blank' => false];
            self::blocks($item, $inner);
            self::flush($inner);
            $state->omits = array_merge($state->omits, $inner->omits);
            if ($inner->formatted) {
                $state->formatted = true;
            }
            $lines = $inner->lines;
            while ($lines && end($lines) === '') {
                array_pop($lines);
            }
            if (!$lines) {
                continue;
            }
            foreach ($lines as $index => $line) {
                $state->lines[] = $index === 0 ? $marker.$line : ($line === '' ? '' : '  '.$line);
            }
        }
    }

    /**
     * Inline element to Markdown.
     */
    protected static function inlineMarkdown(\DOMElement $element, $state)
    {
        $tag = strtolower($element->nodeName);
        self::checkAttributes($element, $state);

        switch ($tag) {
            case 'b':
            case 'strong':
                return self::wrap(self::inlineChildren($element, $state), '**', $state);
            case 'i':
            case 'em':
                return self::wrap(self::inlineChildren($element, $state), '_', $state, $element);
            case 'a':
                $href = trim((string) $element->getAttribute('href'));
                $label = self::inlineChildren($element, $state);
                if ($href === '' || trim($label) === '') {
                    return $label;
                }
                if (!preg_match(self::LINK_SCHEMES, $href)) {
                    $state->omits[] = 'links other than http, https and mailto';

                    return $label;
                }
                $state->formatted = true;
                $label = preg_replace('/(?<!\\\\)([\[\]])/', '\\\\$1', $label);
                $url = str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $href);

                return '['.$label.']('.$url.')';
            case 'br':
                // Inside inline content, a line break: handled by the caller through blocks().
                return "\n";
            case 'img':
                $state->omits[] = 'images';

                return '';
            case 'u':
                $state->omits[] = 'underline';

                return self::inlineChildren($element, $state);
            case 's':
            case 'strike':
            case 'del':
                $state->omits[] = 'strikethrough';

                return self::inlineChildren($element, $state);
            case 'code':
            case 'kbd':
                $state->omits[] = 'code';

                return self::inlineChildren($element, $state);
            case 'sub':
            case 'sup':
            case 'mark':
                $state->omits[] = 'other text styles';

                return self::inlineChildren($element, $state);
            default:
                if (!in_array($tag, self::TRANSPARENT)) {
                    $state->omits[] = 'other layout';
                }

                return self::inlineChildren($element, $state);
        }
    }

    protected static function inlineChildren(\DOMElement $element, $state)
    {
        $out = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= self::escapeText($child->nodeValue);
            } elseif ($child instanceof \DOMElement) {
                $tag = strtolower($child->nodeName);
                if (in_array($tag, ['div', 'p', 'ul', 'ol', 'li', 'blockquote', 'table', 'pre'])) {
                    // A block inside inline formatting: keep its text on its own line.
                    $state->omits[] = 'other layout';
                    $out .= "\n".self::inlineChildren($child, $state)."\n";
                } else {
                    $out .= self::inlineMarkdown($child, $state);
                }
            }
        }

        return $out;
    }

    /**
     * Bold or italic marks around content, with spaces moved outside so the marks still apply,
     * and split at line breaks.
     */
    protected static function wrap($content, $mark, $state, ?\DOMElement $element = null)
    {
        $parts = explode("\n", $content);
        foreach ($parts as $index => $part) {
            $normalised = str_replace("\xC2\xA0", ' ', $part);
            if (trim($normalised) === '') {
                continue;
            }
            $state->formatted = true;
            preg_match('/^(\s*)(.*?)(\s*)$/su', $normalised, $m);
            $use = $mark;
            if ($mark === '_' && $element && count($parts) === 1 && self::touchesWord($element)) {
                $use = '*';
            }
            $parts[$index] = $m[1].$use.$m[2].$use.$m[3];
        }

        return implode("\n", $parts);
    }

    /**
     * Whether a word character is right outside the element, where "_" would not work.
     */
    protected static function touchesWord(\DOMElement $element)
    {
        $previous = $element->previousSibling;
        $next = $element->nextSibling;
        $before = $previous ? (string) $previous->textContent : '';
        $after = $next ? (string) $next->textContent : '';

        return preg_match('/[\p{L}\p{N}]$/u', $before) || preg_match('/^[\p{L}\p{N}]/u', $after);
    }

    /**
     * Text with the characters that would be read as Markdown escaped.
     */
    protected static function escapeText($text)
    {
        $text = str_replace("\n", ' ', $text);
        $text = preg_replace('/\\\\(?=[\\\\`*_{}\[\]()#+\-.!<>|~"\'])/', '\\\\\\\\', $text);
        // * and _ only where they could open or close emphasis.
        $text = preg_replace('/(?<=\S)\*|\*(?=\S)/', '\\\\*', $text);
        $text = preg_replace('/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\\\_', $text);
        if (strpos($text, '](') !== false) {
            $text = str_replace(['[', ']'], ['\\[', '\\]'], $text);
        }

        return $text;
    }

    protected static function checkAttributes(\DOMElement $element, $state)
    {
        $style = trim((string) $element->getAttribute('style'));
        if ($style !== '') {
            $state->omits[] = 'text styles';
        }
        if ($element->hasAttribute('color') || $element->hasAttribute('bgcolor')) {
            $state->omits[] = 'colours';
        }
        if ($element->hasAttribute('align')) {
            $state->omits[] = 'alignment';
        }
    }

    // ------------------------------------------------------------------------------------------
    // Changing part of an existing body.
    // ------------------------------------------------------------------------------------------

    /**
     * Replaces one passage of an existing body, leaving every other byte of its HTML as it was.
     * The passage is plain text as shown in the body (without Markdown marks) and must sit inside
     * one line and one style; the replacement is inline Markdown.
     *
     * @throws ToolError
     */
    public static function replacePassage($html, $find, $replace)
    {
        $find = self::plain(preg_replace('/\\\\([\\\\`*_{}\[\]()#+\-.!<>|~"\'])/', '$1', (string) $find));
        if (trim($find) === '') {
            throw new ToolError('Each edit needs the text to find.');
        }
        if (strpos((string) $replace, "\n") !== false) {
            throw new ToolError('A replacement must fit in one line. To add lines or paragraphs, use "append", or rewrite the whole text.');
        }

        $parts = preg_split('/(<[^>]*>)/', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $found = [];
        foreach ($parts as $index => $part) {
            if ($part === '' || $part[0] === '<') {
                continue;
            }
            $decoded = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $offset = 0;
            while (($position = mb_strpos(self::plain($decoded), $find, $offset, 'UTF-8')) !== false) {
                $found[] = [$index, $decoded, $position];
                $offset = $position + 1;
            }
        }

        if (!$found) {
            $all = self::plain(html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (mb_strpos($all, $find, 0, 'UTF-8') !== false) {
                throw new ToolError('"'.$find.'" crosses a change of style or a line break. Choose a shorter passage, inside one line and one style.');
            }

            throw new ToolError('"'.$find.'" is not in the draft. Copy it exactly as get_conversation shows it, without Markdown marks.');
        }
        if (count($found) > 1) {
            throw new ToolError('"'.$find.'" appears more than once in the draft. Include more of the text around it.');
        }

        list($index, $decoded, $position) = $found[0];
        $length = mb_strlen($find, 'UTF-8');
        $parts[$index] = self::encodeText(mb_substr($decoded, 0, $position, 'UTF-8'))
            .self::inlineHtml((string) $replace)
            .self::encodeText(mb_substr($decoded, $position + $length, null, 'UTF-8'));

        return implode('', $parts);
    }

    /**
     * Text with no-break spaces as plain spaces, for matching.
     */
    protected static function plain($text)
    {
        return str_replace("\xC2\xA0", ' ', $text);
    }

    /**
     * Text encoded as the editor writes it.
     */
    protected static function encodeText($text)
    {
        return str_replace("\xC2\xA0", '&nbsp;', self::escape($text));
    }
}
