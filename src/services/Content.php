<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use craft\helpers\FileHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use HTMLPurifier_Config;
use justinholtweb\reunion\Plugin;
use yii\helpers\HtmlPurifier;
use yii\helpers\Markdown;

/**
 * Turning what a member typed into HTML that is safe to print.
 *
 * **Every post body is hostile.** The pipeline is Markdown (GitHub flavour, via the parser Craft
 * already ships) and then HTMLPurifier with an allowlist, never a blocklist. Markdown passes raw
 * HTML straight through, so the purifier is the security boundary and everything before it is
 * formatting.
 *
 * - Allowed: `p br strong em del code pre blockquote ul ol li a h3–h6 hr`, and `img` only when the
 *   site switched images on, and only over https.
 * - Links are `http`, `https` or `mailto` only, and carry `rel="nofollow ugc noopener"`.
 * - No `style`, no `class`, no `id`, no `on*`, no `data-*`, no iframes, no forms.
 * - Markdown headings `#` and `##` become `h3`/`h4`: a post must not outrank the page's own
 *   headings.
 *
 * Mentions are linked *before* rendering, as Markdown links built from usernames looked up in the
 * users table — never from anything the member wrote as markup — and then go through the purifier
 * like everything else.
 *
 * {@see version()} is stamped on each post. Changing the allowlist bumps it, and posts rendered
 * under an older version are re-rendered from their source the next time they are read.
 */
class Content extends Component
{
    /** Bump whenever the pipeline or the allowlist changes. */
    public const VERSION = 1;

    public function version(): int
    {
        return self::VERSION + (Plugin::getInstance()->getSettings()->allowImages ? 1000 : 0);
    }

    public function render(string $source): string
    {
        $source = $this->normaliseSource($source);

        if ($source === '') {
            return '';
        }

        $source = $this->linkMentions($source);
        $html = Markdown::process($source, 'gfm');

        // Demote top-level headings before purifying, so they survive as h3/h4 rather than being
        // stripped to bare text.
        $html = (string)preg_replace(['/<(\/?)h1(\s|>)/i', '/<(\/?)h2(\s|>)/i'], ['<$1h3$2', '<$1h4$2'], $html);

        return $this->purify($html);
    }

    public function normaliseSource(string $source): string
    {
        $source = str_replace(["\r\n", "\r"], "\n", $source);
        // Control characters other than newline and tab have no business in a post.
        $source = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $source);

        return trim($source);
    }

    public function purify(string $html): string
    {
        $allowImages = Plugin::getInstance()->getSettings()->allowImages;

        $clean = HtmlPurifier::process($html, static function(HTMLPurifier_Config $config) use ($allowImages) {
            $cachePath = Craft::$app->getPath()->getRuntimePath() . DIRECTORY_SEPARATOR . 'reunion-htmlpurifier';
            FileHelper::createDirectory($cachePath);

            $allowed = 'p,br,strong,b,em,i,del,s,code,pre,blockquote,ul,ol[start],li,a[href|title],h3,h4,h5,h6,hr';

            if ($allowImages) {
                $allowed .= ',img[src|alt|title|width|height]';
            }

            $config->set('Cache.SerializerPath', $cachePath);
            $config->set('HTML.Allowed', $allowed);
            $config->set('HTML.Nofollow', true);
            $config->set('HTML.TargetBlank', false);
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
            $config->set('URI.DisableExternalResources', !$allowImages);
            $config->set('Attr.AllowedFrameTargets', []);
            $config->set('Attr.EnableID', false);
            $config->set('AutoFormat.RemoveEmpty', false);
            $config->set('Core.EscapeInvalidTags', false);
            $config->set('HTML.SafeIframe', false);
            $config->set('HTML.SafeObject', false);
            $config->set('HTML.SafeEmbed', false);
        });

        // HTML.Nofollow writes rel="nofollow"; user-generated links also get ugc and noopener.
        $clean = str_replace('rel="nofollow"', 'rel="nofollow ugc noopener"', $clean);

        if ($allowImages) {
            // Only https images: an http image is mixed content, and a tracking pixel either way.
            $clean = (string)preg_replace_callback('/<img\b[^>]*>/i', static function(array $m) {
                return preg_match('/\ssrc="https:\/\//i', $m[0]) ? str_replace('<img ', '<img loading="lazy" ', $m[0]) : '';
            }, $clean);
        }

        return trim($clean);
    }

    /**
     * Usernames mentioned as `@name`, outside code.
     *
     * @return string[]
     */
    public function mentionedUsernames(string $source): array
    {
        $names = [];

        foreach ($this->proseSegments($source) as $segment) {
            if (preg_match_all('/(?<![\w@\/.])@([A-Za-z0-9_][A-Za-z0-9_.\-]{1,49})/', $segment, $m)) {
                foreach ($m[1] as $name) {
                    $names[strtolower(rtrim($name, '.-'))] = rtrim($name, '.-');
                }
            }
        }

        return array_values($names);
    }

    /** @return User[] the mentioned users who exist and are active */
    public function mentionedUsers(string $source): array
    {
        $names = $this->mentionedUsernames($source);

        if ($names === []) {
            return [];
        }

        return User::find()->username(array_slice($names, 0, 20))->status(User::STATUS_ACTIVE)->all();
    }

    private function linkMentions(string $source): string
    {
        $users = [];

        foreach ($this->mentionedUsers($source) as $user) {
            $users[strtolower((string)$user->username)] = $user;
        }

        if ($users === []) {
            return $source;
        }

        $base = Plugin::getInstance()->getSettings()->getForumPath();

        return $this->mapProse($source, static function(string $segment) use ($users, $base) {
            return (string)preg_replace_callback('/(?<![\w@\/.\[])@([A-Za-z0-9_][A-Za-z0-9_.\-]{1,49})/', static function(array $m) use ($users, $base) {
                $name = rtrim($m[1], '.-');
                $trail = substr($m[1], strlen($name));
                $user = $users[strtolower($name)] ?? null;

                if ($user === null || $base === '') {
                    return $m[0];
                }

                $url = UrlHelper::siteUrl($base . '/u/' . rawurlencode((string)$user->username));

                return '[@' . str_replace(['[', ']'], '', (string)$user->username) . '](' . $url . ')' . $trail;
            }, $segment);
        });
    }

    /**
     * The parts of a Markdown source that are prose, i.e. not fenced code, indented code or
     * inline code spans.
     *
     * @return string[]
     */
    private function proseSegments(string $source): array
    {
        $segments = [];
        $this->mapProse($source, static function(string $segment) use (&$segments) {
            $segments[] = $segment;

            return $segment;
        });

        return $segments;
    }

    private function mapProse(string $source, callable $fn): string
    {
        $parts = preg_split('/(```.*?```|~~~.*?~~~|`[^`\n]*`)/s', $source, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$source];
        $out = '';

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $out .= $part;
                continue;
            }

            // Indented code blocks: lines of four spaces or a tab after a blank line.
            $lines = explode("\n", $part);
            $buffer = '';

            foreach ($lines as $j => $line) {
                $isCode = preg_match('/^( {4}|\t)/', $line) === 1;
                if ($isCode) {
                    if ($buffer !== '') {
                        $out .= $fn($buffer);
                        $buffer = '';
                    }

                    $out .= $line . ($j < count($lines) - 1 ? "\n" : '');
                } else {
                    $buffer .= $line . ($j < count($lines) - 1 ? "\n" : '');
                }
            }

            if ($buffer !== '') {
                $out .= $fn($buffer);
            }
        }

        return $out;
    }

    /** A plain-text, single-line, length-capped title. Titles are never HTML. */
    public function cleanTitle(string $title): string
    {
        $title = $this->normaliseSource($title);
        $title = (string)preg_replace('/\s+/u', ' ', $title);
        $max = Plugin::getInstance()->getSettings()->maxTitleLength;

        return mb_substr(trim($title), 0, $max);
    }

    /** Escaped plain text for email and notifications. */
    public function excerpt(string $html, int $length = 200): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }

    /** Count of links a post would carry once rendered — for the new-member link cap. */
    public function countLinks(string $source): int
    {
        $html = $this->render($source);

        return preg_match_all('/<a\s[^>]*href="(?!' . preg_quote(UrlHelper::siteUrl(''), '/') . ')/i', $html) ?: 0;
    }

    public function escape(string $text): string
    {
        return Html::encode($text);
    }
}
