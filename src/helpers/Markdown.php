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

        return str_replace(['<', '>'], ['&lt;', '&gt;'], $text);
    }
}
