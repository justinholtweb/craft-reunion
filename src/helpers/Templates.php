<?php

declare(strict_types=1);

namespace justinholtweb\reunion\helpers;

use Craft;
use craft\helpers\Template;
use craft\web\View;
use Twig\Markup;

/**
 * Rendering the shipped front end, with the site allowed to overrule any single template.
 *
 * Each page and partial is looked for first at `templates/reunion/<name>.twig` in the *site's*
 * templates and rendered there in site mode; otherwise the plugin's own copy at
 * `reunion/_site/<name>` renders in CP mode. Pages render their content and are then wrapped in
 * `_layout`, so a site that wants its own chrome overrides only `reunion/_layout.twig` and
 * keeps every page.
 */
abstract class Templates
{
    /** @param array<string, mixed> $variables */
    public static function render(string $name, array $variables = []): string
    {
        $view = Craft::$app->getView();

        if ($view->doesTemplateExist('reunion/' . $name, View::TEMPLATE_MODE_SITE)) {
            return $view->renderTemplate('reunion/' . $name, $variables, View::TEMPLATE_MODE_SITE);
        }

        return $view->renderTemplate('reunion/_site/' . $name, $variables, View::TEMPLATE_MODE_CP);
    }

    /** @param array<string, mixed> $variables */
    public static function markup(string $name, array $variables = []): Markup
    {
        return Template::raw(self::render($name, $variables));
    }

    /**
     * A whole page: the content template, wrapped in the layout.
     *
     * @param array<string, mixed> $variables
     */
    public static function page(string $name, array $variables = []): string
    {
        $content = self::render($name, $variables);

        return self::render('_layout', $variables + [
            'content' => Template::raw($content),
            'page' => $name,
        ]);
    }

    public static function isOverridden(string $name): bool
    {
        return Craft::$app->getView()->doesTemplateExist('reunion/' . $name, View::TEMPLATE_MODE_SITE);
    }
}
