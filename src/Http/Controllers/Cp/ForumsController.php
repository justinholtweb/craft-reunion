<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Http\Controllers\Cp;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Table;
use CraftCms\Cms\Ui\Nodes\TemplateContent;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Reunion;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\t;

/**
 * Forum configuration: the forum tree, a forum's settings, delete, reorder, and the counter tools.
 *
 * Forums are project config, so changing one needs `allowAdminChanges` as well as the
 * `reunion:manageForums` permission (routes/cp.php); where admin changes are off the screens are
 * read-only. Recounting and auditing change no configuration, only counters, so they don't.
 */
class ForumsController
{
    use RespondsWithFlash;

    public function __construct(private readonly Reunion $plugin) {}

    /** The forum tree as a table, and the counter check and rebuild. */
    public function index(Request $request): CpScreenResponse
    {
        $editable = self::allowAdminChanges();
        $rows = [];

        foreach ($this->plugin->forums->getAllForums() as $forum) {
            $tags = array_filter([
                $forum->enabled ? null : t('Hidden', category: 'reunion'),
                $forum->isClosed ? t('Closed', category: 'reunion') : null,
                $forum->isQuestion ? t('Q&A', category: 'reunion') : null,
            ]);
            $indent = str_repeat('— ', $forum->getDepth());

            $rows[] = [
                'id' => $forum->id,
                'name' => ['label' => $indent.$forum->name.($tags !== [] ? ' ('.implode(', ', $tags).')' : ''), 'url' => $forum->getCpEditUrl()],
                'handle' => ['html' => '<code>'.e((string) $forum->handle).'</code>'],
                'type' => $forum->getIsCategory() ? t('Category', category: 'reunion') : t('Forum', category: 'reunion'),
                'read' => $forum->getReadAccessLabel(),
                'posting' => $forum->getIsCategory() ? '—' : $forum->getPostAccessLabel(),
                'topics' => number_format($forum->topicCount),
                'posts' => number_format($forum->postCount),
                '_status' => $forum->enabled,
                '_deletable' => $editable,
                '_deleteUrl' => cp_url('reunion/forums/'.$forum->id),
                '_deleteConfirmMessage' => t('Delete “{name}”? It must be empty.', ['name' => $forum->name], category: 'reunion'),
            ];
        }

        $table = Table::make('reunion-forums')
            ->columns([
                ['key' => 'name', 'label' => t('Name', category: 'reunion'), 'width' => '2fr'],
                ['key' => 'handle', 'label' => t('Handle', category: 'reunion')],
                ['key' => 'type', 'label' => t('Type', category: 'reunion')],
                ['key' => 'read', 'label' => t('Who can read', category: 'reunion')],
                ['key' => 'posting', 'label' => t('Posting', category: 'reunion')],
                ['key' => 'topics', 'label' => t('Topics', category: 'reunion'), 'thin' => true],
                ['key' => 'posts', 'label' => t('Posts', category: 'reunion'), 'thin' => true],
            ])
            ->rows($rows)
            ->emptyMessage(t('No forums yet.', category: 'reunion'));

        if ($editable) {
            $table
                ->createAction(t('New forum', category: 'reunion'), cp_url('reunion/forums/new'))
                ->createActionInPageHeader()
                ->deletable();
        }

        $problems = $request->boolean('audit') ? $this->plugin->counters->audit() : null;

        return new CpScreenResponse()
            ->title(t('Forums', category: 'reunion'))
            ->selectedSubnavItem('forums')
            ->ui(Ui::make([
                ...($editable ? [] : [
                    Callout::make('reunion-forums-readonly', t('Forums are project config, and admin changes are off on this environment.', category: 'reunion'))
                        ->variant('warning'),
                ]),
                $table,
                Heading::make('reunion-counters', t('Counters', category: 'reunion'))
                    ->description(t('Topic, post and member counts are kept up to date as people post. If they ever disagree with the posts — after an import or a database restore — rebuild them from source.', category: 'reunion')),
                ...$this->auditResult($problems),
                TemplateContent::make('reunion-counters-tools', $this->counterTools())->trusted(),
            ]));
    }

    public function create(): CpScreenResponse
    {
        return $this->screen(new Forum);
    }

    public function edit(int $forumId): CpScreenResponse
    {
        return $this->screen($this->forum($forumId));
    }

    public function save(Request $request): Response
    {
        $this->requireAdminChanges();
        $forums = $this->plugin->forums;
        $forumId = $request->integer('forumId') ?: null;
        $forum = $forumId !== null ? $this->forum($forumId) : new Forum;

        $forum->name = trim((string) $request->input('name', ''));
        $forum->handle = trim((string) $request->input('handle', ''));
        $forum->slug = strtolower(trim((string) $request->input('slug', '')));
        $forum->description = trim((string) $request->input('description', '')) ?: null;
        $forum->type = (string) $request->input('type', Forum::TYPE_FORUM);
        $forum->readAccess = (string) $request->input('readAccess', Forum::READ_PUBLIC);
        $forum->postAccess = (string) $request->input('postAccess', Forum::POST_MEMBERS);
        $forum->isClosed = $request->boolean('isClosed');
        $forum->isQuestion = $request->boolean('isQuestion');
        $forum->enabled = $request->has('enabled') ? $request->boolean('enabled') : true;
        $forum->sortOrder = $request->filled('sortOrder') ? max(0, $request->integer('sortOrder')) : $forum->sortOrder;

        $parentId = $request->integer('parentId') ?: null;
        $forum->parentId = $parentId;
        $forum->parentUid = $parentId !== null ? $forums->getForumById($parentId)?->uid : null;

        // A forum that already holds topics cannot become a category. Checked before validating, and
        // added after it, because validate() clears earlier errors.
        $holdsTopics = $forum->id !== null && $forum->type === Forum::TYPE_CATEGORY && $forums->countTopics((int) $forum->id) > 0;

        if ($holdsTopics) {
            $forum->validate();
            $forum->addError('type', t('This forum has topics, so it can’t become a category.', category: 'reunion'));
        }

        if ($holdsTopics || ! $forums->saveForum($forum)) {
            // Inertia keeps the form as it was and shows these against their fields.
            throw ValidationException::withMessages($forum->errors()->getMessages());
        }

        return $this->asSuccess(t('Forum saved.', category: 'reunion'), redirect: cp_url('reunion/forums'));
    }

    /** Refused while the forum holds topics or other forums: the message says which. */
    public function destroy(int $forumId): Response
    {
        $this->requireAdminChanges();

        try {
            $this->plugin->forums->deleteForum($this->forum($forumId));
        } catch (RuntimeException $e) {
            return $this->asFailure($e->getMessage());
        }

        return $this->asSuccess(t('Forum deleted.', category: 'reunion'), redirect: cp_url('reunion/forums'));
    }

    /** Sibling order, as Reunion 5's JSON endpoint took it: `{ids: [...]}` in the new order. */
    public function reorder(Request $request): JsonResponse
    {
        $this->requireAdminChanges();
        $forums = $this->plugin->forums;
        $uids = [];

        foreach ((array) $request->input('ids', []) as $id) {
            if (($uid = $forums->getForumById((int) $id)?->uid) !== null) {
                $uids[] = $uid;
            }
        }

        $forums->reorder($uids);

        return response()->json(['success' => true]);
    }

    /** Rebuild every counter and pointer from source. */
    public function recount(): Response
    {
        $stats = $this->plugin->counters->recount();

        return $this->asSuccess(t('Recounted {topics} topics in {forums} forums; {fixed} topics were corrected.', [
            'topics' => $stats['topics'] ?? 0,
            'forums' => $stats['forums'] ?? 0,
            'fixed' => $stats['fixedTopics'] ?? 0,
        ], category: 'reunion'), $stats, cp_url('reunion/forums'));
    }

    // -------------------------------------------------------------------------

    private function screen(Forum $forum): CpScreenResponse
    {
        $forums = $this->plugin->forums;
        $editable = self::allowAdminChanges();
        $isNew = $forum->id === null;
        $restrictedAllowed = $this->plugin->allows('restrictedForums');
        $solvedAllowed = $this->plugin->allows('solved');
        $title = $isNew ? t('New forum', category: 'reunion') : (string) $forum->name;
        $pro = fn (string $label, bool $allowed) => $allowed ? $label : $label.' (Pro)';

        $parents = [['label' => t('None (top level)', category: 'reunion'), 'value' => '']];

        foreach ($forums->getAllForums() as $candidate) {
            // Not itself, and nothing inside it.
            if ($forum->id !== null && ($candidate->id === $forum->id || in_array($forum->id, $forums->getAncestorIds($candidate), true))) {
                continue;
            }

            $parents[] = ['label' => str_repeat('— ', $candidate->getDepth()).$candidate->name, 'value' => (int) $candidate->id];
        }

        $readOptions = [
            ['label' => t('Everyone, including guests', category: 'reunion'), 'value' => Forum::READ_PUBLIC],
            ['label' => t('Signed-in members', category: 'reunion'), 'value' => Forum::READ_MEMBERS],
            [
                'label' => $pro(t('Restricted to permitted groups', category: 'reunion'), $restrictedAllowed),
                'value' => Forum::READ_RESTRICTED,
                'disabled' => ! $restrictedAllowed && $forum->readAccess !== Forum::READ_RESTRICTED,
            ],
        ];

        $postOptions = [
            ['label' => t('Any member who can read it', category: 'reunion'), 'value' => Forum::POST_MEMBERS],
            ['label' => t('Moderators only (members can still reply)', category: 'reunion'), 'value' => Forum::POST_MODERATORS],
            [
                'label' => $pro(t('Permitted groups only', category: 'reunion'), $restrictedAllowed),
                'value' => Forum::POST_RESTRICTED,
                'disabled' => ! $restrictedAllowed && $forum->postAccess !== Forum::POST_RESTRICTED,
            ],
        ];

        $ui = Ui::make([
            ...($editable ? [] : [
                Callout::make('reunion-forum-readonly', t('Forums are project config, and admin changes are off on this environment.', category: 'reunion'))
                    ->variant('warning'),
            ]),
            HiddenField::make('forumId'),
            Field::make(t('Name', category: 'reunion'), Text::make('name')->autofocus($isNew))
                ->required(),
            Field::make(t('Handle', category: 'reunion'), Text::make('handle')->monospace())
                ->instructions(t('How templates refer to this forum, e.g. `craft.reunion.forum(\'general\')`.', category: 'reunion')),
            Field::make(t('URL slug', category: 'reunion'), Text::make('slug')->monospace())
                ->instructions(t('The forum lives at `/{base}/f/{slug}`.', ['base' => $this->plugin->getSettings()->getForumPath()], category: 'reunion')),
            Field::make(t('Description', category: 'reunion'), Textarea::make('description')->rows(2)),
            Field::make(t('Parent', category: 'reunion'), Choice::make('parentId')->options($parents)),
            Field::make(t('Type', category: 'reunion'), Choice::make('type')->options([
                ['label' => t('Forum', category: 'reunion'), 'value' => Forum::TYPE_FORUM],
                ['label' => t('Category', category: 'reunion'), 'value' => Forum::TYPE_CATEGORY],
            ]))->instructions(t('A category only holds other forums; a forum holds topics.', category: 'reunion')),
            Field::make(t('Who can read it', category: 'reunion'), Choice::make('readAccess')->options($readOptions))
                ->instructions(t('Restrictions inherit: a forum inside a members-only category is members-only. “Restricted” uses the per-forum permissions under Settings → Users → User groups → Reunion.', category: 'reunion'))
                ->warning(! $restrictedAllowed && $forum->readAccess === Forum::READ_RESTRICTED
                    ? t('On Lite, a restricted forum is visible to moderators only.', category: 'reunion')
                    : null),
            Field::make(t('Who can start topics', category: 'reunion'), Choice::make('postAccess')->options($postOptions)),
            Field::make(t('Closed', category: 'reunion'), Lightswitch::make('isClosed'))
                ->instructions(t('Read-only for members; moderators can still post.', category: 'reunion')),
            Field::make($pro(t('Questions and answers', category: 'reunion'), $solvedAllowed), Lightswitch::make('isQuestion'))
                ->instructions(t('Topic authors can mark one reply as the accepted answer.', category: 'reunion')),
            Field::make(t('Visible', category: 'reunion'), Lightswitch::make('enabled'))
                ->instructions(t('A hidden forum is seen only by its moderators.', category: 'reunion')),
            Field::make(t('Position', category: 'reunion'), Number::make('sortOrder')->min(0)->size(4))
                ->instructions(t('Order among its siblings.', category: 'reunion')),
        ]);

        $context = new UiContext(
            values: [
                'forumId' => $forum->id,
                'name' => $forum->name,
                'handle' => $forum->handle,
                'slug' => $forum->slug,
                'description' => $forum->description,
                'parentId' => $forum->parentId ?? '',
                'type' => $forum->type,
                'readAccess' => $forum->readAccess,
                'postAccess' => $forum->postAccess,
                'isClosed' => $forum->isClosed,
                'isQuestion' => $forum->isQuestion,
                'enabled' => $forum->enabled,
                'sortOrder' => $forum->sortOrder,
            ],
            errors: $forum->errors()->getMessages(),
            mode: $editable ? ControlMode::Editable : ControlMode::ReadOnly,
        );

        $response = new CpScreenResponse()
            ->title($title)
            ->selectedSubnavItem('forums')
            ->crumbs([
                new ActionItem()->label('Reunion')->href(cp_url('reunion')),
                new ActionItem()->label(t('Forums', category: 'reunion'))->href(cp_url('reunion/forums')),
            ])
            ->redirectUrl(cp_url('reunion/forums'))
            ->ui($ui, $context, $editable ? ['submit' => ['method' => 'post', 'url' => cp_url('reunion/forums')]] : []);

        if (! $isNew && $editable) {
            $response->addAltAction(t('Delete forum', category: 'reunion'), [
                'variant' => 'danger',
                'action' => [
                    'type' => 'http',
                    'method' => 'DELETE',
                    'url' => cp_url('reunion/forums/'.$forum->id),
                    'confirm' => t('Delete this forum? It must be empty.', category: 'reunion'),
                ],
            ]);
        }

        return $response;
    }

    /**
     * The audit's answer, when it was asked for (`?audit=1`).
     *
     * @param  list<string>|null  $problems
     * @return list<Callout|TemplateContent>
     */
    private function auditResult(?array $problems): array
    {
        if ($problems === null) {
            return [];
        }

        if ($problems === []) {
            return [Callout::make('reunion-audit-ok', t('Every counter and pointer agrees with the posts.', category: 'reunion'))];
        }

        $items = implode('', array_map(
            static fn (string $problem) => '<li><code>'.e($problem).'</code></li>',
            array_slice($problems, 0, 25),
        ));

        return [
            Callout::make('reunion-audit-problems', t('{n} counters or pointers disagree with the posts. Recount to fix them.', ['n' => count($problems)], category: 'reunion'))
                ->variant('warning'),
            TemplateContent::make('reunion-audit-list', '<div class="reunion-counters"><ul>'.$items.'</ul></div>'),
        ];
    }

    /**
     * "Check counters" (a link) and "Recount everything" (a form posting to the recount route).
     * Trusted markup, built here with every value escaped: the Ui page has no form of its own
     * (no `submit`), so this form nests in nothing.
     */
    private function counterTools(): string
    {
        return sprintf(
            '<div class="reunion-counters"><form method="post" action="%s" accept-charset="UTF-8" class="reunion-toolbar" data-reunion-confirm="%s">%s<a class="reunion-btn" href="%s">%s</a><button type="submit" class="reunion-btn">%s</button></form></div>',
            e(cp_url('reunion/forums/recount')),
            e(t('Rebuild every counter from the posts? On a big forum this takes a while.', category: 'reunion')),
            csrf_field(),
            e(cp_url('reunion/forums', ['audit' => 1])),
            e(t('Check counters', category: 'reunion')),
            e(t('Recount everything', category: 'reunion')),
        );
    }

    private function forum(int $forumId): Forum
    {
        return $this->plugin->forums->getForumById($forumId) ?? abort(404);
    }

    private static function allowAdminChanges(): bool
    {
        return Cms::config()->allowAdminChanges;
    }

    private function requireAdminChanges(): void
    {
        abort_unless(self::allowAdminChanges(), 403, t('Forums can’t be changed on this environment.', category: 'reunion'));
    }
}
