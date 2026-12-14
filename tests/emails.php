<?php

// Covers the HTML helper only, so it needs no Craft project: `php tests/emails.php`.
require_once dirname(__DIR__) . '/src/helpers/EmailHtml.php';

use verbb\base\helpers\EmailHtml;

function check(string $name, bool $passed): void
{
    if (!$passed) {
        throw new RuntimeException("FAIL $name");
    }

    echo "PASS $name\n";
}

$button = 'bgcolor="#111111"';

// Buttons
$html = EmailHtml::style("<p>Hi</p>\n<p><a href=\"https://a.test/?a=1&amp;b=2\">Open</a></p>\n<p><a href=\"https://b.test\">Other</a></p>");
check('The first standalone link becomes the button', substr_count($html, $button) === 1 && str_contains($html, '>Open</a></td>'));
check('The button keeps its address', str_contains($html, 'href="https://a.test/?a=1&amp;b=2"'));
check('Later standalone links stay as links', str_contains($html, '<a href="https://b.test" style="color:#0f172a;text-decoration:underline;">Other</a>'));
check('A link within a sentence stays as a link', !str_contains(EmailHtml::style('<p>See <a href="#">this</a>.</p>'), $button));
check('Two links on one line stay as links', !str_contains(EmailHtml::style('<p><a href="#">A</a> <a href="#">B</a></p>'), $button));
check('A bare address stays as a link', !str_contains(EmailHtml::style('<p><a href="https://a.test">https://a.test</a></p>'), $button));
check('An email address stays as a link', !str_contains(EmailHtml::style('<p><a href="mailto:a@b.test">a@b.test</a></p>'), $button));
check('A linked image stays as it is', !str_contains(EmailHtml::style('<p><a href="#"><img src="x.png"></a></p>'), $button));
check('A button label can have formatting', str_contains(EmailHtml::style('<p><a href="#"><strong>Open</strong></a></p>'), $button));

// Styles
check('Existing styles are kept', EmailHtml::style('<p style="color:red">Hi</p>') === '<p style="color:red">Hi</p>');
check('A link with its own style is not a button', !str_contains(EmailHtml::style('<p><a style="color:red" href="#">Hi</a></p>'), $button));
check('Tags with similar names are left alone', EmailHtml::style('<picture></picture><abbr>x</abbr>') === '<picture></picture><abbr>x</abbr>');
check('Attributes can contain a closing bracket', str_starts_with(EmailHtml::style('<p title="a > b">Hi</p>'), '<p title="a > b" style="'));
check('Void tags stay valid', preg_match('~^<hr style="[^"]+"/>$~', EmailHtml::style('<hr />')) === 1 && preg_match('~^<hr style="[^"]+">$~', EmailHtml::style('<hr>')) === 1);

check('A symbol link is large with no underline', str_contains(EmailHtml::style('<p><a href="#" title="4">★</a> <a href="#">Go</a></p>'), '<a href="#" title="4" style="font-size:26px;') && !str_contains(EmailHtml::style('<p>x <a href="#">Go</a></p>'), '26px'));

// Detection
check('Documents are recognised', EmailHtml::isDocument("<!DOCTYPE html>\n<html>") && EmailHtml::isDocument('<body class="x">') && !EmailHtml::isDocument('<p>html body</p>'));
check('An opening heading is recognised', EmailHtml::startsWithHeading("\n<h1>Hi</h1>") && !EmailHtml::startsWithHeading('<p>Hi</p><h1>Hi</h1>'));

// Inbox preview
check('An encoded subject is plain text', EmailHtml::plainText('Tom &amp; &lt;b&gt;Jo&lt;/b&gt; \\[Hi\\](x)') === 'Tom & <b>Jo</b> [Hi](x)');
check('A plain subject is unchanged', EmailHtml::plainText('R&D: 5 < 6 \\ 7?') === 'R&D: 5 < 6 \\ 7?');
check('The excerpt is plain text', EmailHtml::excerpt('<style>p{}</style><p>Tom &amp; Ann</p><p>Hi</p>') === 'Tom & Ann Hi');
check('The excerpt is shortened by character', mb_strlen(EmailHtml::excerpt('<p>' . str_repeat('é', 300) . '</p>')) === 120);

echo "All email checks passed.\n";
