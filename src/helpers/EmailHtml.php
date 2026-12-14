<?php
namespace verbb\base\helpers;

/**
 * Styles the HTML Markdown makes from a system message. Email clients are unreliable with stylesheets, so each tag gets
 * its own styles. Tags that already have a `style` attribute are left alone.
 */
class EmailHtml
{
    // Static Methods
    // =========================================================================

    public static function style(string $html): string
    {
        $html = self::_addButton($html);

        // A link that's only a symbol, such as a star to rate something, needs to be big enough to tap.
        $html = self::_replace('~<a(?![^>]*\sstyle\s*=)(' . self::ATTRIBUTES . ')>(\p{So}+)</a>~iu', fn(array $match): string => '<a' . $match[1] . ' style="' . self::SYMBOL_LINK_STYLE . '">' . $match[2] . '</a>', $html);

        return self::_replace('~<(p|h[1-3]|ul|ol|li|blockquote|pre|code|hr|a|img)(' . self::ATTRIBUTES . ')>~i', function(array $match): string {
            $style = self::STYLES[strtolower($match[1])];

            if (preg_match('~\sstyle\s*=~i', $match[2])) {
                return $match[0];
            }

            // Last, so anything that looks for `<a href=` still finds it, but before a void tag's slash.
            return '<' . $match[1] . preg_replace('~\s*(/?)$~', ' style="' . $style . '"$1', $match[2], 1) . '>';
        }, $html);
    }

    public static function button(string $label, string $attributes): string
    {
        // Outlook on Windows ignores padding on links, so the cell carries it there.
        return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:22px 0;border-collapse:separate;"><tr>'
            . '<td bgcolor="#111111" style="background:#111111;border-radius:6px;mso-padding-alt:12px 20px;">'
            . '<a' . $attributes . ' style="display:inline-block;padding:12px 20px;border-radius:6px;background:#111111;color:#ffffff;font-size:15px;line-height:20px;font-weight:600;text-decoration:none;">'
            . $label . '</a></td></tr></table>';
    }

    public static function isDocument(string $html): bool
    {
        return (bool)preg_match('~<(?:!doctype|html|body)\b~i', $html);
    }

    public static function startsWithHeading(string $html): bool
    {
        return (bool)preg_match('~^\s*<h[1-3]\b~i', $html);
    }

    /**
     * The line an inbox shows beside the subject. Without one, it would repeat the site's name.
     */
    public static function excerpt(string $html, int $length = 120): string
    {
        $html = preg_replace('~<(style|script|head)\b.*?</\1>~is', '', $html) ?? '';
        $text = html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('~\s+~u', ' ', $text) ?? '');

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)) . '…' : $text;
    }

    /**
     * A subject as plain text. Plugins encode names and titles so Markdown leaves them alone, and the subject gets the
     * same values as the body. The layout escapes the result.
     */
    public static function plainText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return self::_replace('~\\\\([\\\\`*_{}\[\]()#+\-.!|<>])~', fn(array $match): string => $match[1], $value);
    }

    /**
     * The first link on a line of its own becomes the button, so it can be edited in a system message without HTML.
     */
    private static function _addButton(string $html): string
    {
        $done = false;

        return self::_replace('~<p>\s*<a(' . self::ATTRIBUTES . ')>((?:(?!</?(?:a|p|img)\b).)+)</a>\s*</p>~is', function(array $match) use (&$done): string {
            // A bare address is there to be read or copied, and makes a poor button.
            $isAddress = (bool)preg_match('~^\s*(?:https?://|www\.|mailto:)|^\S+@\S+$~i', strip_tags($match[2]));

            if ($done || $isAddress || preg_match('~\sstyle\s*=~i', $match[1])) {
                return $match[0];
            }

            $done = true;

            return self::button($match[2], $match[1]);
        }, $html);
    }

    /**
     * Keep the original if the pattern fails, such as on invalid UTF-8 or a very long message.
     */
    private static function _replace(string $pattern, callable $callback, string $html): string
    {
        return preg_replace_callback($pattern, $callback, $html) ?? $html;
    }


    // Constants
    // =========================================================================

    private const ATTRIBUTES = '(?:\s(?:[^>"\']|"[^"]*"|\'[^\']*\')*)?';

    private const SYMBOL_LINK_STYLE = 'font-size:26px;line-height:1.3;color:#0f172a;text-decoration:none;';

    private const STYLES = [
        'p' => 'margin:0 0 16px;font-size:15px;line-height:1.6;color:#334155;',
        'h1' => 'margin:0 0 12px;font-size:22px;line-height:1.3;font-weight:700;color:#0f172a;',
        'h2' => 'margin:26px 0 10px;font-size:17px;line-height:1.4;font-weight:700;color:#0f172a;',
        'h3' => 'margin:22px 0 8px;font-size:15px;line-height:1.4;font-weight:700;color:#0f172a;',
        'ul' => 'margin:0 0 16px;padding:0 0 0 22px;font-size:15px;line-height:1.6;color:#334155;',
        'ol' => 'margin:0 0 16px;padding:0 0 0 22px;font-size:15px;line-height:1.6;color:#334155;',
        'li' => 'margin:0 0 6px;',
        'blockquote' => 'margin:0 0 16px;padding:2px 0 2px 14px;border-left:3px solid #e2e8f0;color:#334155;',
        'pre' => 'margin:0 0 16px;padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;font-size:13px;line-height:1.55;color:#334155;white-space:pre-wrap;',
        'code' => 'font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px;',
        'hr' => 'margin:24px 0;border:0;border-top:1px solid #e2e8f0;',
        'a' => 'color:#0f172a;text-decoration:underline;',
        'img' => 'max-width:100%;height:auto;border:0;',
    ];
}
