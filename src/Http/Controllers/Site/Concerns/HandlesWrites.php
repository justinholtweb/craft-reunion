<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Http\Controllers\Site\Concerns;

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

use function CraftCms\Cms\currentUserElement;

/**
 * What every Reunion write shares: a signed-in member (Reunion 5's `requireLogin()`), required
 * body params, and going back to the page the form was on.
 *
 * `routes/actions.php` is also mounted on the public site action prefix, so the login check here
 * is the gate, not the route group.
 */
trait HandlesWrites
{
    /**
     * The signed-in member. A guest gets Craft's login redirect (or a 401 for a JSON request),
     * which is what Reunion 5's `requireLogin()` did.
     */
    protected function me(): User
    {
        return currentUserElement() ?? throw new AuthenticationException;
    }

    /**
     * Reunion 5's `getRequiredBodyParam()`: a 400 when the param is missing. Laravel turns an
     * empty string into null, so an empty value is missing too.
     */
    protected function required(Request $request, string $name): mixed
    {
        $value = $request->post($name);

        if ($value === null) {
            abort(400, sprintf('Request missing required body param “%s”.', $name));
        }

        return $value;
    }

    /** Reunion 5's `getAcceptsJson()`: the client asked for JSON in its `Accept` header. */
    protected function wantsJson(Request $request): bool
    {
        return $request->wantsJson();
    }

    /** Back to the referring page when it's on this site, else the site's home page. */
    protected function back(Request $request): RedirectResponse
    {
        $referrer = (string) $request->headers->get('referer', '');
        $site = Url::siteUrl();

        return redirect($referrer !== '' && str_starts_with($referrer, $site) ? $referrer : $site);
    }
}
