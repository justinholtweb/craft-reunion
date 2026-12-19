<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\Facades\Plugins;
use CraftCms\Cms\User\Elements\User;
use Throwable;

/**
 * Soft integrations with sibling plugins, found at runtime and never imported.
 *
 * - **Memberz**: link a forum profile to the Memberz profile, and use its avatars.
 * - **Pigeon**: "Send a private message" on a forum profile, posting to Pigeon's own
 *   `pigeon/threads/start` action. Reunion never writes to Pigeon's tables.
 *
 * Everything is reached through the `Plugins` facade, `class_exists()` and `method_exists()`, so
 * an update to either plugin that renames something — or a site where neither has a Craft 6
 * version yet — degrades to "the link is not shown", never to a fatal.
 */
class Integrations
{
    /**
     * Where a Craft 6 Memberz may keep its template variable (Craft 5's was
     * `justinholtweb\memberz\twig\MemberzVariable`, which can't be installed beside Craft 6).
     *
     * @var list<string>
     */
    private const array MEMBERZ_VARIABLES = [
        'JustinHoltWeb\\Memberz\\Variables\\MemberzVariable',
        'JustinHoltWeb\\Memberz\\Twig\\MemberzVariable',
    ];

    private ?object $memberz = null;

    private bool $memberzResolved = false;

    private function plugin(string $handle): ?object
    {
        try {
            return Plugins::isPluginEnabled($handle) ? Plugins::getPlugin($handle) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function memberzVariable(): ?object
    {
        if ($this->memberzResolved) {
            return $this->memberz;
        }

        $this->memberzResolved = true;

        if ($this->plugin('memberz') === null) {
            return null;
        }

        foreach (self::MEMBERZ_VARIABLES as $class) {
            if (class_exists($class)) { // @phpstan-ignore function.impossibleType (absent unless Memberz is installed)
                return $this->memberz = app($class);
            }
        }

        return null;
    }

    public function memberzProfileUrl(User $user): ?string
    {
        try {
            $variable = $this->memberzVariable();
            $url = $variable !== null && method_exists($variable, 'profileUrl') ? $variable->profileUrl($user) : null;

            return is_string($url) && $url !== '' ? $url : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** An avatar URL: Memberz's if it has one, then Craft's own photo, else null (initials). */
    public function avatarUrl(User $user, int $size = 64): ?string
    {
        try {
            $variable = $this->memberzVariable();

            if ($variable !== null && method_exists($variable, 'avatarUrl')) {
                $url = $variable->avatarUrl($user, $size);

                if (is_string($url) && $url !== '') {
                    return $url;
                }
            }

            $photo = $user->getPhoto();

            return $photo?->getUrl(['width' => $size, 'height' => $size, 'mode' => 'crop']) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    public function initials(User $user): string
    {
        $name = trim((string) ($user->getFriendlyName() ?? $user->username));
        $parts = preg_split('/\s+/u', $name) ?: [];
        $initials = '';

        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= mb_strtoupper(mb_substr($part, 0, 1));
        }

        return $initials !== '' ? $initials : '?';
    }

    /** Whether the viewer can be offered "Send a private message" to this member via Pigeon. */
    public function canMessage(?User $viewer, User $member): bool
    {
        if ($viewer === null || $viewer->id === $member->id) {
            return false;
        }

        $pigeon = $this->plugin('pigeon');

        if ($pigeon === null || ! method_exists($pigeon, 'getSettings')) {
            return false;
        }

        try {
            $settings = $pigeon->getSettings();

            return is_object($settings) && (bool) ($settings->allowUserThreads ?? false);
        } catch (Throwable) {
            return false;
        }
    }
}
