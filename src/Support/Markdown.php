<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Support;

/**
 * Escaping member-controlled text for a Markdown context.
 *
 * Craft renders a system message's body as Markdown after the Twig variables are substituted, so a
 * topic title or display name of `[Reset your password](https://evil.example)` would otherwise
 * arrive as a real link in an email that comes from the site. Every value a member controls goes
 * through {@see escape()} before it reaches a Markdown template — notifications and digests both.
 *
 * **Craft 6.** The HTML part of a system message is rendered with Twig autoescaping on, *then*
 * parsed as Markdown (`RenderSystemMessageAction`), so `<`, `>` and `&` are already made harmless
 * there and must not be touched here: Reunion 5 wrote them as entities, which Craft 6 would now
 * escape a second time and show as `&lt;`. Everything Markdown treats as syntax is backslash-escaped
 * instead — including `:`, because GitHub-flavoured autolinking turns a bare `https://evil.example`
 * or `www.evil.example` into a link however the rest of the text is escaped, and an escaped colon
 * or dot is a character no URL matcher accepts. The text part is the same string unparsed, so it
 * shows the backslashes; it never shows a link.
 */
final class Markdown
{
    public static function escape(string $text): string
    {
        // Newlines would let a value start its own block (a heading, a list, a quote).
        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return addcslashes($text, '\\`*_{}[]()#!|~+-.:');
    }
}
