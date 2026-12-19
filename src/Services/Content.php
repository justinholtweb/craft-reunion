<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use JustinHoltWeb\Reunion\Reunion;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\MarkdownConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Turning what a member typed into HTML that is safe to print.
 *
 * **Every post body is hostile.** The pipeline is Markdown (CommonMark with GitHub's autolinks and
 * strikethrough, via `league/commonmark`, which Craft 6 ships) and then `symfony/html-sanitizer`
 * with an allowlist, never a blocklist. The sanitizer is the security boundary and everything
 * before it is formatting — but in Craft 6 the parser is a second wall too: raw HTML in the source
 * is **escaped** (`html_input: escape`), so it reaches the page as visible text, and unsafe link
 * schemes (`javascript:`, `vbscript:`, `file:`, `data:` other than images) never become links.
 *
 * - Allowed: `p br strong b em i del s code pre blockquote ul ol[start] li a h3–h6 hr`, and `img`
 *   only when the site switched images on, and only over https.
 * - Links are `http`, `https`, `mailto` or relative, and carry `rel="nofollow ugc noopener"`.
 * - No `style`, no `class`, no `id`, no `on*`, no `data-*`, no iframes, no forms, no inputs.
 * - Markdown headings `#` and `##` become `h3`/`h4`: a post must not outrank the page's own
 *   headings.
 * - Anything else the parser could emit loses its tag and keeps its text, as HTMLPurifier did.
 *
 * Mentions are linked *before* rendering, as Markdown links built from usernames looked up in the
 * users table — never from anything the member wrote as markup — and then go through the sanitizer
 * like everything else.
 *
 * {@see version()} is stamped on each post. Changing the pipeline or the allowlist bumps it, and
 * posts rendered under an older version are re-rendered from their source the next time they are
 * read (`Post::getBody()`).
 *
 * Craft's own `HtmlSanitizers` manager is deliberately not used: a site can change its default
 * config, and this allowlist must not move with it.
 */
class Content
{
    /**
     * Bump whenever the pipeline or the allowlist changes.
     *
     * 2: Craft 6 — league/commonmark + symfony/html-sanitizer replaced cebe/markdown + HTMLPurifier,
     * so everything Reunion 5 stored re-renders through the new pipeline on first read.
     */
    public const int VERSION = 2;

    /** Deeper nesting than this renders as text: a thousand `>` must not recurse a thousand times. */
    private const int MAX_NESTING = 20;

    /** @var array<string, MarkdownConverter> */
    private array $converters = [];

    /** @var array<string, HtmlSanitizer> */
    private array $sanitizers = [];

    public function version(): int
    {
        return self::VERSION + ($this->allowImages() ? 1000 : 0);
    }

    public function render(string $source): string
    {
        $source = $this->normaliseSource($source);

        if ($source === '') {
            return '';
        }

        $source = $this->linkMentions($source);
        $html = $this->converter()->convert($source)->getContent();

        return $this->purify($html);
    }

    public function normaliseSource(string $source): string
    {
        $source = str_replace(["\r\n", "\r"], "\n", $source);
        // Control characters other than newline and tab have no business in a post.
        $source = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $source);

        return trim($source);
    }

    public function purify(string $html): string
    {
        $allowImages = $this->allowImages();
        $clean = $this->sanitizer($allowImages)->sanitize($html);

        if ($allowImages) {
            // Only https images: an http image is mixed content, and a tracking pixel either way.
            // The sanitizer already dropped any other `src`; an image left without one goes too.
            $clean = (string) preg_replace_callback('/<img\b[^>]*>/i', static function (array $m): string {
                return preg_match('/\ssrc="https:\/\//i', $m[0]) ? $m[0] : '';
            }, $clean);
        }

        return trim($clean);
    }

    /**
     * Usernames mentioned as `@name`, outside code.
     *
     * @return list<string>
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

    /** @return list<User> the mentioned users who exist and are active */
    public function mentionedUsers(string $source): array
    {
        $names = $this->mentionedUsernames($source);

        if ($names === []) {
            return [];
        }

        /** @var list<User> $users */
        $users = array_values(User::find()->username(array_slice($names, 0, 20))->status(User::STATUS_ACTIVE)->all());

        return $users;
    }

    private function linkMentions(string $source): string
    {
        $users = [];

        foreach ($this->mentionedUsers($source) as $user) {
            $users[strtolower((string) $user->username)] = $user;
        }

        if ($users === []) {
            return $source;
        }

        $base = Reunion::getInstance()->getSettings()->getForumPath();

        return $this->mapProse($source, static function (string $segment) use ($users, $base): string {
            return (string) preg_replace_callback('/(?<![\w@\/.\[])@([A-Za-z0-9_][A-Za-z0-9_.\-]{1,49})/', static function (array $m) use ($users, $base): string {
                $name = rtrim($m[1], '.-');
                $trail = substr($m[1], strlen($name));
                $user = $users[strtolower($name)] ?? null;

                if ($user === null || $base === '') {
                    return $m[0];
                }

                $url = Url::siteUrl($base.'/u/'.rawurlencode((string) $user->username));

                return '[@'.str_replace(['[', ']'], '', (string) $user->username).']('.$url.')'.$trail;
            }, $segment);
        });
    }

    /**
     * The parts of a Markdown source that are prose, i.e. not fenced code, indented code or
     * inline code spans.
     *
     * @return list<string>
     */
    private function proseSegments(string $source): array
    {
        $segments = [];
        $this->mapProse($source, static function (string $segment) use (&$segments): string {
            $segments[] = $segment;

            return $segment;
        });

        return $segments;
    }

    /** @param callable(string): string $fn */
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

                    $out .= $line.($j < count($lines) - 1 ? "\n" : '');
                } else {
                    $buffer .= $line.($j < count($lines) - 1 ? "\n" : '');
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
        $title = (string) preg_replace('/\s+/u', ' ', $title);
        $max = Reunion::getInstance()->getSettings()->maxTitleLength;

        return mb_substr(trim($title), 0, $max);
    }

    /** Plain text for email and notifications (not HTML-escaped: escape for the context it goes to). */
    public function excerpt(string $html, int $length = 200): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1).'…' : $text;
    }

    /** Count of links a post would carry once rendered — for the new-member link cap. */
    public function countLinks(string $source): int
    {
        $html = $this->render($source);

        return preg_match_all('/<a\s[^>]*href="(?!'.preg_quote(Url::siteUrl(''), '/').')/i', $html) ?: 0;
    }

    public function escape(string $text): string
    {
        return e($text);
    }

    // The pipeline
    // -------------------------------------------------------------------------

    private function allowImages(): bool
    {
        return Reunion::getInstance()->getSettings()->allowImages;
    }

    private function converter(): MarkdownConverter
    {
        return $this->converters['gfm'] ??= $this->makeConverter();
    }

    /**
     * CommonMark plus the parts of GitHub's flavour that produce allowed markup: bare-URL autolinks
     * and `~~strikethrough~~`. Tables and task lists are left out — their tags aren't on the
     * allowlist (Reunion 5 stripped them to run-together cell text), so a pipe table stays readable
     * as the text the member typed. Single newlines stay soft, as in Reunion 5's `gfm` flavour.
     */
    private function makeConverter(): MarkdownConverter
    {
        $environment = new Environment([
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
            'max_nesting_level' => self::MAX_NESTING,
            'renderer' => ['soft_break' => "\n"],
        ]);

        $environment->addExtension(new CommonMarkCoreExtension);
        $environment->addExtension(new AutolinkExtension);
        $environment->addExtension(new StrikethroughExtension);

        // Demote top-level headings, so they survive as h3/h4 rather than being stripped to text.
        $environment->addEventListener(DocumentParsedEvent::class, static function (DocumentParsedEvent $event): void {
            foreach ($event->getDocument()->iterator() as $node) {
                if ($node instanceof Heading && $node->getLevel() < 3) {
                    $node->setLevel($node->getLevel() + 2);
                }
            }
        });

        return new MarkdownConverter($environment);
    }

    private function sanitizer(bool $allowImages): HtmlSanitizer
    {
        return $this->sanitizers[$allowImages ? 'images' : 'text'] ??= new HtmlSanitizer($this->sanitizerConfig($allowImages));
    }

    private function sanitizerConfig(bool $allowImages): HtmlSanitizerConfig
    {
        $config = new HtmlSanitizerConfig()
            // Unknown tags go, their text stays (HTMLPurifier's behaviour).
            ->defaultAction(HtmlSanitizerAction::Block)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks()
            ->forceAttribute('a', 'rel', 'nofollow ugc noopener')
            // Bounded upstream by maxPostLength; the default 20,000 bytes would cut long posts.
            ->withMaxInputLength(-1);

        foreach (['p', 'br', 'strong', 'b', 'em', 'i', 'del', 's', 'code', 'pre', 'blockquote', 'ul', 'li', 'h3', 'h4', 'h5', 'h6', 'hr'] as $element) {
            $config = $config->allowElement($element);
        }

        $config = $config
            ->allowElement('ol', ['start'])
            ->allowElement('a', ['href', 'title']);

        // Gone with their contents, should anything ever produce them.
        foreach (['script', 'style', 'template', 'noscript', 'iframe', 'frame', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select', 'textarea', 'svg', 'math', 'video', 'audio', 'source', 'link', 'meta', 'base'] as $element) {
            $config = $config->dropElement($element);
        }

        if ($allowImages) {
            return $config
                ->allowElement('img', ['src', 'alt', 'title', 'width', 'height'])
                ->allowMediaSchemes(['https'])
                ->allowRelativeMedias(false)
                ->forceAttribute('img', 'loading', 'lazy');
        }

        return $config->dropElement('img');
    }
}
