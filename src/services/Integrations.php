<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\elements\User;
use Throwable;

/**
 * Soft integrations with sibling plugins, found at runtime and never imported.
 *
 * - **Memberz**: link a forum profile to the Memberz profile, and use its avatars.
 * - **Pigeon**: "Send a private message" on a forum profile, posting to Pigeon's own
 *   `pigeon/threads/start` action. Reunion never writes to Pigeon's tables.
 *
 * Everything is reached through `getPlugins()` and `method_exists`, so an update to either plugin
 * that renames something degrades to "the link is not shown", never to a fatal.
 */
class Integrations extends Component
{
    private function plugin(string $handle): ?object
    {
        $plugins = Craft::$app->getPlugins();

        return $plugins->isPluginEnabled($handle) ? $plugins->getPlugin($handle) : null;
    }

    private function memberzVariable(): ?object
    {
        if ($this->plugin('memberz') === null) {
            return null;
        }

        $class = 'justinholtweb\\memberz\\twig\\MemberzVariable';

        return class_exists($class) ? new $class() : null;
    }

    public function memberzProfileUrl(User $user): ?string
    {
        try {
            $variable = $this->memberzVariable();

            return $variable !== null && method_exists($variable, 'profileUrl') ? $variable->profileUrl($user) : null;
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
        $name = trim((string)($user->getFriendlyName() ?? $user->username));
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

        if ($pigeon === null || !method_exists($pigeon, 'getSettings')) {
            return false;
        }

        try {
            return (bool)($pigeon->getSettings()->allowUserThreads ?? false);
        } catch (Throwable) {
            return false;
        }
    }
}
