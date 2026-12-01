<?php

declare(strict_types=1);

namespace justinholtweb\reunion\helpers;

/**
 * Escaping member-controlled text for a Markdown context.
 *
 * Craft renders a system message's body as Markdown after the Twig variables are substituted, so a
 * topic title or display name of `[Reset your password](https://evil.example)` would otherwise
 * arrive as a real link in an email that comes from the site. Every value a member controls goes
 * through {@see escape()} before it reaches a Markdown template — notifications and digests both.
 */
abstract class Markdown
{
    public static function escape(string $text): string
    {
        // Newlines would let a value start its own block (a heading, a list, a quote).
        $text = (string)preg_replace('/\s+/u', ' ', $text);
        $text = addcslashes($text, '\\`*_{}[]()#!|~+-.');
        $text = str_replace(['<', '>'], ['&lt;', '&gt;'], $text);

        // Escaping punctuation does not stop GitHub-flavoured autolinking: a bare
        // `https://evil.example` or `www.evil.example` still becomes a link. Encode every colon and
        // the dot after `www` as entities, so the text reads the same and nothing matches a URL.
        $text = str_replace(':', '&#58;', $text);

        return (string)preg_replace('/\b(www)\\?\./i', '$1&#46;', $text);
    }
}
