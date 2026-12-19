<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use JustinHoltWeb\Reunion\Models\Settings;
use JustinHoltWeb\Reunion\Reunion;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Reunion's settings, on Craft's standard plugin settings screen (Settings → Plugins → Reunion).
 *
 * Craft resolves this against the settings model's values, saves through
 * `Plugins::savePluginSettings()` into project config, shows validation errors against each field,
 * and makes the screen read-only where admin changes are off. Nothing here is `required`: a
 * required setting stops a fresh install saving any setting until it is filled in.
 *
 * Grouping, labels and instructions follow Reunion 5's settings screen. Pro settings save on Lite
 * too, and take effect once Pro is active.
 */
class SettingsScreen
{
    public function __construct(private readonly Reunion $plugin) {}

    public function ui(UiContext $context): Ui
    {
        $isPro = $this->plugin->isPro();

        return Ui::make([
            ...(Cms::config()->allowAdminChanges ? [] : [
                Callout::make('reunion-settings-readonly', t('Settings are project config, and admin changes are off on this environment.', category: 'reunion'))
                    ->variant('warning'),
            ]),

            Heading::make('reunion-front-end', t('Front end', category: 'reunion')),
            Field::make(t('Forum URL', category: 'reunion'), Text::make('forumPath')->monospace()->placeholder('forums'))
                ->instructions(t('The forums live under this path. Leave empty to switch the shipped pages off and build your own with `craft.reunion`.', category: 'reunion')),
            Field::make(t('Topics per page', category: 'reunion'), $this->number('topicsPerPage', 5, 100)),
            Field::make(t('Posts per page', category: 'reunion'), $this->number('postsPerPage', 5, 100)),

            Heading::make('reunion-posting', t('Posting', category: 'reunion')),
            Field::make(t('Edit window (minutes)', category: 'reunion'), $this->number('editWindowMinutes'))
                ->instructions(t('How long authors can edit their own posts. 0 means always. Moderators can always edit.', category: 'reunion')),
            Field::make(t('Authors can delete their own replies', category: 'reunion'), Lightswitch::make('allowAuthorDelete'))
                ->instructions(t('Within the edit window.', category: 'reunion')),
            Field::make(t('Allow images in posts', category: 'reunion'), Lightswitch::make('allowImages'))
                ->instructions(t('https images only. Off by default: an image in a post is a request to someone else’s server from every reader.', category: 'reunion')),
            Field::make(t('Longest post (characters)', category: 'reunion'), $this->number('maxPostLength', 100, 200000)),
            Field::make(t('Longest title (characters)', category: 'reunion'), $this->number('maxTitleLength', 20, 255)),

            Heading::make('reunion-moderation', t('Moderation and spam', category: 'reunion')),
            Field::make(t('Hold posts for review', category: 'reunion'), Choice::make('moderationMode')->withoutPlaceholder()->options([
                ['label' => t('Never', category: 'reunion'), 'value' => Settings::MODERATION_NONE],
                ['label' => t('A member’s first post', category: 'reunion'), 'value' => Settings::MODERATION_FIRST],
                ['label' => t('Every post', category: 'reunion'), 'value' => Settings::MODERATION_ALL],
            ])),
            Field::make(t('Seconds between posts', category: 'reunion'), $this->number('minSecondsBetweenPosts'))
                ->instructions(t('Per member. Moderators are exempt.', category: 'reunion')),
            Field::make(t('Topics per hour', category: 'reunion'), $this->number('maxTopicsPerHour')),
            Field::make(t('Posts per hour', category: 'reunion'), $this->number('maxPostsPerHour')),
            Field::make(t('A member is new until they have this many posts', category: 'reunion'), $this->number('newMemberPostThreshold')),
            Field::make(t('Links a new member’s post may carry', category: 'reunion'), $this->number('newMemberLinkLimit'))
                ->instructions(t('More than this and the post is held for review.', category: 'reunion')),
            Field::make(t('Blocked words', category: 'reunion'), Textarea::make('blockedWords')->rows(4))
                ->instructions(t('One per line, matched as whole words.', category: 'reunion')),
            Field::make(t('When a blocked word is used', category: 'reunion'), Choice::make('blockedWordsAction')->withoutPlaceholder()->options([
                ['label' => t('Hold for review', category: 'reunion'), 'value' => 'hold'],
                ['label' => t('File as spam', category: 'reunion'), 'value' => 'spam'],
            ])),
            Field::make(t('Honeypot field name', category: 'reunion'), Text::make('honeypotField')->monospace()->placeholder('reunionWebsite')),
            Field::make(t('Minimum seconds to fill a form', category: 'reunion'), $this->number('minSubmitSeconds')),
            Field::make(t('Akismet API key', category: 'reunion'), Text::make('akismetKey')->monospace()->placeholder('$AKISMET_API_KEY'))
                ->instructions(t('Optional. An environment variable is best (`$AKISMET_API_KEY`). If Akismet can’t be reached, posts are let through.', category: 'reunion')),

            Heading::make('reunion-notifications', t('Notifications', category: 'reunion'))
                ->description(t('The wording of each email is under Settings → Email → System Messages.', category: 'reunion')),
            Field::make(t('Send notifications', category: 'reunion'), Lightswitch::make('notificationsEnabled')),
            Field::make(t('Follow your own topics automatically', category: 'reunion'), Lightswitch::make('autoSubscribeOwnTopics')),
            Field::make(t('Follow topics you reply to automatically', category: 'reunion'), Lightswitch::make('autoSubscribeOnReply')),
            Field::make(t('Email members when they’re @mentioned', category: 'reunion'), Lightswitch::make('notifyMentions')),
            Field::make(t('Email moderators when a post is held', category: 'reunion'), Lightswitch::make('notifyModeratorsOfHeld')),
            Field::make(t('Send from the queue', category: 'reunion'), Lightswitch::make('queueNotifications'))
                ->instructions(t('Recommended, so posting never waits for the mail server.', category: 'reunion')),
            Field::make(t('Unread tracking window (days)', category: 'reunion'), $this->number('unreadDays', 1, 3650))
                ->instructions(t('Older topics count as read.', category: 'reunion')),

            Heading::make('reunion-pro', t('Pro', category: 'reunion'))
                ->description($isPro ? null : t('Saved now, used once Pro is active.', category: 'reunion')),
            Field::make(t('Reactions', category: 'reunion'), Text::make('reactions')->monospace()->placeholder('like,love,laugh,thanks,wow'))
                ->instructions(t('The reactions members can add, comma-separated, in the order they appear. Available: {list}.', ['list' => $this->reactionList()], category: 'reunion')),
            Field::make(t('Reports that hide a post', category: 'reunion'), $this->number('reportThreshold'))
                ->instructions(t('0 means reports never hide anything by themselves.', category: 'reunion')),
            Field::make(t('Trust levels', category: 'reunion'), Lightswitch::make('trustEnabled'))
                ->instructions(t('Level 0 posts are held; level 2 and up skip first-post review and the link cap.', category: 'reunion')),
            Field::make(t('Level 1: posts', category: 'reunion'), $this->number('trust1Posts')),
            Field::make(t('Level 1: days since joining', category: 'reunion'), $this->number('trust1Days')),
            Field::make(t('Level 2: posts', category: 'reunion'), $this->number('trust2Posts')),
            Field::make(t('Level 2: days since joining', category: 'reunion'), $this->number('trust2Days')),
            Field::make(t('Level 3: posts', category: 'reunion'), $this->number('trust3Posts')),
            Field::make(t('Level 3: days since joining', category: 'reunion'), $this->number('trust3Days')),
            Field::make(t('Attachment volume', category: 'reunion'), Choice::make('attachmentVolumeUid')->options($this->volumeOptions())),
            Field::make(t('Allowed file types', category: 'reunion'), Text::make('attachmentExtensions')->monospace())
                ->instructions(t('Comma-separated. Scriptable types (php, html, svg, js…) are refused whatever this says.', category: 'reunion')),
            Field::make(t('Largest file (KB)', category: 'reunion'), $this->number('attachmentMaxKb')),
            Field::make(t('Files per post', category: 'reunion'), $this->number('attachmentMaxFiles')),
            Field::make(t('Weekly digests go out on', category: 'reunion'), Choice::make('digestWeekday')->withoutPlaceholder()->options($this->weekdayOptions())),
        ]);
    }

    private function number(string $name, int $min = 0, ?int $max = null): Number
    {
        return Number::make($name)->min($min)->max($max)->size(6);
    }

    /** "👍 like, ❤️ love, …" */
    private function reactionList(): string
    {
        $list = [];

        foreach (Settings::REACTION_EMOJI as $key => $emoji) {
            $list[] = "{$emoji} `{$key}`";
        }

        return implode(', ', $list);
    }

    /** @return list<array{label: string, value: string}> */
    private function volumeOptions(): array
    {
        $options = [['label' => t('None (attachments off)', category: 'reunion'), 'value' => '']];

        try {
            foreach (Volumes::getAllVolumes() as $volume) {
                $options[] = ['label' => (string) $volume->name, 'value' => (string) $volume->uid];
            }
        } catch (Throwable) {
            // Volumes can't be read before Craft is installed; the setting still renders.
        }

        return $options;
    }

    /** @return list<array{label: string, value: int}> */
    private function weekdayOptions(): array
    {
        return [
            ['label' => t('Monday', category: 'reunion'), 'value' => 1],
            ['label' => t('Tuesday', category: 'reunion'), 'value' => 2],
            ['label' => t('Wednesday', category: 'reunion'), 'value' => 3],
            ['label' => t('Thursday', category: 'reunion'), 'value' => 4],
            ['label' => t('Friday', category: 'reunion'), 'value' => 5],
            ['label' => t('Saturday', category: 'reunion'), 'value' => 6],
            ['label' => t('Sunday', category: 'reunion'), 'value' => 7],
        ];
    }
}
