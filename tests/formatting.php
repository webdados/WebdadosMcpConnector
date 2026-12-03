<?php
/**
 * Markdown to the editor's HTML and back (Support/Formatting.php), with plain PHP: no FreeScout
 * needed. The HTML expected here is what FreeScout's reply editor writes and keeps, checked in
 * the real editor by tests/sandbox/editor.sh.
 *
 * Usage: php tests/formatting.php   (prints ALL OK, or the failures and exit code 1)
 */
require __DIR__.'/../Mcp/ToolError.php';
require __DIR__.'/../Support/Formatting.php';

use Modules\WebdadosMcpConnector\Mcp\ToolError;
use Modules\WebdadosMcpConnector\Support\Formatting;

$failed = 0;
function check($label, $actual, $expected)
{
    global $failed;
    if ($actual === $expected) {
        echo "  ok   $label\n";
    } else {
        $failed = 1;
        echo "  FAIL $label\n       expected: ".var_export($expected, true)."\n       actual:   ".var_export($actual, true)."\n";
    }
}

echo "1. Markdown to the editor's HTML\n";
check('plain text: one <div> per line, empty <div> per blank line', Formatting::toHtml("Hi Ana,\n\nLine one\nline two\n\nBye"),
    '<div>Hi Ana,</div><div><br></div><div>Line one</div><div>line two</div><div><br></div><div>Bye</div>');
check('Windows line breaks and surrounding blank lines', Formatting::toHtml("\r\n\r\nA\r\n\r\nB\r\n\r\n"), '<div>A</div><div><br></div><div>B</div>');
check('HTML in the text stays text, quotes as typed', Formatting::toHtml('<b>not html</b> & "q" \'s'), '<div>&lt;b&gt;not html&lt;/b&gt; &amp; "q" \'s</div>');
check('bold, italic, both', Formatting::toHtml('**bold** and *italic* and _also_ and ***both*** and __bold__'),
    '<div><b>bold</b> and <i>italic</i> and <i>also</i> and <b><i>both</i></b> and <b>bold</b></div>');
check('italic inside bold, bold inside italic', Formatting::toHtml('**a _b_** _c **d**_ **e *f***'),
    '<div><b>a <i>b</i></b> <i>c <b>d</b></i> <b>e <i>f</i></b></div>');
check('marks that are not emphasis stay text', Formatting::toHtml('5 * 3 * 2, snake_case_name, a ** b, file_*.txt, **'),
    '<div>5 * 3 * 2, snake_case_name, a ** b, file_*.txt, **</div>');
check('backslash escapes', Formatting::toHtml('\\*not italic\\* and \\_x\\_ and C:\\path'), '<div>*not italic* and _x_ and C:\\path</div>');
check('links: http, https, mailto', Formatting::toHtml('[our site](https://example.com/a?b=1&c=2) [mail](mailto:a@example.com) [x](http://e.com/p_(1))'),
    '<div><a href="https://example.com/a?b=1&amp;c=2">our site</a> <a href="mailto:a@example.com">mail</a> <a href="http://e.com/p_(1)">x</a></div>');
check('links with other schemes stay text', Formatting::toHtml('[x](javascript:alert(1)) [y](ftp://e.com) [z](www.e.com) [](https://e.com)'),
    '<div>[x](javascript:alert(1)) [y](ftp://e.com) [z](www.e.com) [](https://e.com)</div>');
check('a quote in a link address is escaped', Formatting::toHtml('[x](https://e.com/"onmouseover=1)'), '<div><a href="https://e.com/&quot;onmouseover=1">x</a></div>');
check('bold link label', Formatting::toHtml('[**Order** 12](https://e.com)'), '<div><a href="https://e.com"><b>Order</b> 12</a></div>');
check('bare addresses stay text, as typed in the editor', Formatting::toHtml('See https://e.com/x_y_z'), '<div>See https://e.com/x_y_z</div>');
check('bulleted and numbered lists', Formatting::toHtml("Before\n- one\n- **two**\n\n1. first\n2) second\n\nAfter"),
    '<div>Before</div><ul><li>one</li><li><b>two</b></li></ul><div><br></div><ol><li>first</li><li>second</li></ol><div><br></div><div>After</div>');
check('* and + bullets, a list right after another kind', Formatting::toHtml("* a\n+ b\n1. c"), '<ul><li>a</li><li>b</li></ul><ol><li>c</li></ol>');
check('an indented line continues the item, an unindented one ends the list', Formatting::toHtml("- a\n  more\n- b\nText"),
    '<ul><li>a<br>more</li><li>b</li></ul><div>Text</div>');
check('escaped list marker is text', Formatting::toHtml("\\- not a list\n1\\. nor this"), '<div>- not a list</div><div>1. nor this</div>');
check('headings and code are text', Formatting::toHtml("# Title\n`code`"), '<div># Title</div><div>`code`</div>');
check('UTF-8 kept', Formatting::toHtml('Olá, “aspas” ç € **ção**'), '<div>Olá, “aspas” ç € <b>ção</b></div>');

echo "2. Editor HTML to Markdown\n";
$typed = '<div>Hello Ana,</div><div><br></div><div>First line<br>second line</div><div>Plain <b>bold</b>&nbsp;and <i>italic</i>&nbsp;and words &amp; &lt;tag&gt; "q"</div><ul><li>item one</li><li>item <b>two</b></li></ul><div><b>Between</b></div><ol><li><b>first</b></li><li><b>second</b></li></ol><div><b>See&nbsp;</b><a href="https://example.com/a?b=1&amp;c=2" target="_blank">our site</a></div>';
$result = Formatting::inspect($typed);
check('what the editor wrote, as Markdown', $result['markdown'],
    "Hello Ana,\n\nFirst line\nsecond line\nPlain **bold** and _italic_ and words & <tag> \"q\"\n- item one\n- item **two**\n**Between**\n1. **first**\n2. **second**\n**See** [our site](https://example.com/a?b=1&c=2)");
check('nothing omitted, formatted', [$result['omits'], $result['formatted']], [[], true]);
check('old connector <p> bodies: paragraphs apart, not formatted', [Formatting::toMarkdown('<p>Hi</p><p>a<br>b</p>'), Formatting::hasFormatting('<p>Hi</p><p>a<br>b</p>')], ["Hi\n\na\nb", false]);
check('text that looks like Markdown is escaped', Formatting::toMarkdown('<div>- dash</div><div>2. two</div><div>*star* snake_case _x [a](b)</div>'),
    "\\- dash\n2\\. two\n\\*star\\* snake_case \\_x \\[a\\](b)");
check('italic touching a word uses *', Formatting::toMarkdown('<div>un<i>believ</i>able</div>'), 'un*believ*able');
check('empty items and empty bold dropped', Formatting::toMarkdown('<ul><li>a</li><li><b><br></b></li></ul><div><b><br></b></div>'), "- a");
check('<br> inside an item is an indented line', Formatting::toMarkdown('<ul><li>a<br>b</li><li><div>c</div></li></ul>'), "- a\n  b\n- c");
$omitting = Formatting::inspect('<div><u>under</u> <span style="color:red">red</span> <img src="x.png"> <a href="tel:123">call</a></div><blockquote>q</blockquote><ul><li>a<ul><li>b</li></ul></li></ul>');
check('what Markdown cannot carry is listed', $omitting['omits'], ['images', 'links other than http, https and mailto', 'nested lists', 'quotes', 'text styles', 'underline']);

echo "3. Round trips\n";
foreach ([
    "Hi Ana,\n\nLine one\nline two",
    "**Bold** _it_ [link](https://e.com/?a=1&b=2) & <x>\n\n- one\n- **two** and _three_\n  next line\n\n1. a\n2. b\n\n\nTwo blank lines above",
    "5 * 3, snake_case, \\*literal\\*, C:\\Windows\n1\\. not a list\n\\- nor this",
    "**a _b_** _c **d**_ un*believ*able",
] as $index => $markdown) {
    $html = Formatting::toHtml($markdown);
    check('Markdown -> HTML -> Markdown '.($index + 1), Formatting::toMarkdown($html), $markdown);
    check('HTML -> Markdown -> HTML '.($index + 1), Formatting::toHtml(Formatting::toMarkdown($html)), $html);
}
$editor = '<div>Hello Ana,</div><div><br></div><div>Plain <b>bold</b> and <i>italic</i></div><ul><li>item one</li><li>item <b>two</b></li></ul><div><br></div><div>See <a href="https://example.com/a?b=1&amp;c=2">our site</a> now.</div>';
check('editor HTML -> Markdown -> same HTML', Formatting::toHtml(Formatting::toMarkdown($editor)), $editor);

echo "4. Changing one passage\n";
$body = '<div>Hi <b>Ana</b>,</div><div><br></div><div>See our site&nbsp;now &amp; "then".</div><div><u>Underlined</u> stays.</div>';
check('replaced, every other byte kept', Formatting::replacePassage($body, 'our site now', '[our site](https://e.com) **now**'),
    '<div>Hi <b>Ana</b>,</div><div><br></div><div>See <a href="https://e.com">our site</a> <b>now</b> &amp; "then".</div><div><u>Underlined</u> stays.</div>');
check('inside formatting', Formatting::replacePassage($body, 'Underlined', 'Still underlined'), str_replace('<u>Underlined</u>', '<u>Still underlined</u>', $body));
check('text with & and quotes', Formatting::replacePassage($body, '& "then"', 'and later'), str_replace('&amp; "then"', 'and later', $body));
foreach ([
    ['Hi Ana', 'crosses a change of style'],
    ['missing', 'is not in the draft'],
    ['s', 'appears more than once'],
] as $case) {
    try {
        Formatting::replacePassage($body, $case[0], 'x');
        check('refused: '.$case[0], 'not refused', $case[1]);
    } catch (ToolError $e) {
        check('refused: '.$case[0], strpos($e->getMessage(), $case[1]) !== false, true);
    }
}
try {
    Formatting::replacePassage($body, 'our site', "two\nlines");
    check('refused: replacement with a line break', 'not refused', 'refused');
} catch (ToolError $e) {
    check('refused: replacement with a line break', true, true);
}

echo "\n".($failed ? "SOME CHECKS FAILED\n" : "ALL OK\n");
exit($failed);
