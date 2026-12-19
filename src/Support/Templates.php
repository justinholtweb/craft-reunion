<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Support;

use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateResolver;
use Illuminate\Support\HtmlString;
use JustinHoltWeb\Reunion\Reunion;

use function CraftCms\Cms\pageTemplate;
use function CraftCms\Cms\template;

/**
 * Rendering the shipped front end, with the site allowed to overrule any single template.
 *
 * Each page and partial is looked for first at `templates/reunion/<name>` in the *site's*
 * templates — Reunion 5's documented override path — and otherwise rendered as `_reunion/<name>`,
 * the plugin's site template root, where Craft itself lets a site's `templates/_reunion/<name>`
 * win over the shipped `resources/site/<name>.twig`. Everything renders in site mode.
 *
 * The engine follows the file: Craft's site template extensions include `blade.php`, so a site
 * may override any one template as `templates/reunion/<name>.blade.php` and the rest keep
 * rendering in Twig. Variables are the same either way, and the `reunion` global (Twig
 * `reunion.x` / `craft.reunion.x`, Blade `$reunion->x()`) is available in both.
 *
 * Pages render their content and are then wrapped in `_layout`, so a site that wants its own
 * chrome overrides only `reunion/_layout` and keeps every page.
 */
final class Templates
{
    /** Reunion 5's override folder in the site's templates. */
    public const string OVERRIDE_ROOT = 'reunion';

    /** The plugin's own site template root ({@see Reunion::$siteTemplateRoots}). */
    public const string SHIPPED_ROOT = '_reunion';

    /** @param array<string, mixed> $variables */
    public static function render(string $name, array $variables = []): string
    {
        return template(self::resolve($name), $variables, TemplateMode::Site);
    }

    /** @param array<string, mixed> $variables */
    public static function markup(string $name, array $variables = []): HtmlString
    {
        return new HtmlString(self::render($name, $variables));
    }

    /**
     * A whole page: the content template, wrapped in the layout.
     *
     * The layout is a *page* template: only a page render fills in `head()`/`beginBody()`/
     * `endBody()` (Blade: `@craftHead`, `@craftBeginBody`, `@craftEndBody`), which is where the
     * stylesheets and scripts registered on `HtmlStack` are written. Assets registered while the
     * content rendered are still on the stack when the layout drains it.
     *
     * @param  array<string, mixed>  $variables
     */
    public static function page(string $name, array $variables = []): string
    {
        $content = self::render($name, $variables);
        $variables += ['content' => new HtmlString($content), 'page' => $name];

        return pageTemplate(self::resolve('_layout'), $variables, TemplateMode::Site);
    }

    public static function isOverridden(string $name): bool
    {
        return app(TemplateResolver::class)->exists(self::OVERRIDE_ROOT.'/'.$name, TemplateMode::Site);
    }

    /** The template path to render for a shipped name: the site's override, else the plugin's own. */
    public static function resolve(string $name): string
    {
        $name = ltrim($name, '/');

        return self::isOverridden($name) ? self::OVERRIDE_ROOT.'/'.$name : self::SHIPPED_ROOT.'/'.$name;
    }
}
