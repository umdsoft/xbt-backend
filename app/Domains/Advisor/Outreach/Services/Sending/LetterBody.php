<?php

declare(strict_types=1);

namespace App\Domains\Advisor\Outreach\Services\Sending;

use Illuminate\Support\HtmlString;

/**
 * Turns a letter body (plain text written by an AI, therefore untrusted) into
 * HTML paragraphs for the HTML part of the letter.
 *
 * Safety model: the text is never trusted as markup. It is split into plain
 * text and bare http(s) URLs FIRST, then every piece is escaped with e(), so
 * `<script>` or any raw HTML in the body arrives as visible text. Only the
 * <p>, <br> and <a> tags this class writes itself are real markup.
 */
final class LetterBody
{
    /** Bare http(s) URL; the scheme is fixed, so javascript:/data: can never become a link. */
    private const URL = '~\bhttps?://[^\s<>"\'`\x00-\x1f\x7f]+~iu';

    /** Punctuation that ends a sentence rather than the URL ("see https://x.uz."). */
    private const TRAILING = ['.', ',', ';', ':', '!', '?', "'", '"', '»', '”', '’', ')', ']', '}'];

    /** Long URLs wrap through the body cell's overflow-wrap, only when they do not fit. */
    private const LINK_STYLE = 'color:#1a4f8b;text-decoration:underline;';

    /**
     * Paragraphs split on blank lines; single line breaks become <br>.
     *
     * @return array<int, HtmlString>
     */
    public static function paragraphs(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $blocks = preg_split('/\n(?:[ \t]*\n)+/', trim($text)) ?: [];

        $out = [];
        foreach ($blocks as $block) {
            $lines = array_map(fn (string $line): string => self::line(rtrim($line)), explode("\n", trim($block, "\n")));
            if (implode('', $lines) !== '') {
                $out[] = new HtmlString(implode("<br>\n", $lines));
            }
        }

        return $out;
    }

    /** First words of the body for the inbox preview line (plain text, not escaped). */
    public static function excerpt(string $text, int $limit = 140): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($flat) > $limit ? rtrim(mb_substr($flat, 0, $limit - 1)).'…' : $flat;
    }

    /** One line: escaped text with bare URLs turned into links. */
    private static function line(string $line): string
    {
        $html = '';
        $offset = 0;

        preg_match_all(self::URL, $line, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$url, $start]) {
            $url = self::trimUrl($url);
            if (! preg_match('~^https?://[^/?#]+~i', $url)) {
                continue;   // no host left ("https://."): stays plain text
            }
            $html .= e(substr($line, $offset, $start - $offset))
                .'<a href="'.e($url).'" style="'.self::LINK_STYLE.'">'.e($url).'</a>';
            $offset = $start + strlen($url);
        }

        return $html.e(substr($line, $offset));
    }

    /** Drop trailing sentence punctuation; keep a ")" that closes a "(" inside the URL. */
    private static function trimUrl(string $url): string
    {
        while ($url !== '' && in_array($last = mb_substr($url, -1), self::TRAILING, true)) {
            if ($last === ')' && substr_count($url, '(') >= substr_count($url, ')')) {
                break;
            }
            $url = substr($url, 0, -strlen($last));
        }

        return $url;
    }
}
