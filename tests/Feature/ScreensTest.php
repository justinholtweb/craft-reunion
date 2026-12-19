<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\Search;
use Illuminate\Testing\TestResponse;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Services\Access;

use function CraftCms\Cms\cp_url;

/*
 | Every front-end page and control panel screen, rendered — compiling a template proves its
 | syntax, only rendering one proves it works. Each page must answer 200 with a marker in the body
 | (so an error page served as a 200 still fails), on Lite and on Pro.
 */

dataset('editions', ['lite', 'pro']);

beforeEach(function () {
    $this->settings(['notificationsEnabled' => false]);

    $this->category = $this->makeForum('scrcat', ['name' => 'Screen category', 'type' => Forum::TYPE_CATEGORY]);
    $this->forum = $this->makeForum('scrforum', [
        'name' => 'Screen forum', 'parentId' => $this->category->id, 'description' => 'Where screens are checked', 'isQuestion' => true,
    ]);
    $this->admin = $this->admin();
    $this->member = $this->makeUser('scrmember');
    $this->member->firstName = 'Screen';
    $this->member->lastName = 'Member';
    Elements::saveElement($this->member);
    $this->moderator = $this->makeUser('scrmod', [Access::moderatePermission($this->forum)]);

    /**
     * The 5.x fixture: a Q&A forum with a 25-post topic (two pages), a poll on Pro, and — on Pro — a
     * reaction and an open report on the last reply.
     */
    $this->fixture = function (string $edition): void {
        $edition === 'pro' ? $this->pro() : $this->lite();
        $posting = $this->reunion()->posting;

        $this->topic = $posting->startTopic($this->member, $this->forum, 'Screen check topic', "Hello **screens**. Hi @{$this->admin->username}\n\n> a quote\n\n```\ncode\n```", [], [
            'poll' => ['question' => 'Does it render?', 'options' => "Yes\nNo"],
        ])->topic;

        for ($i = 1; $i <= 24; $i++) {
            $posting->reply($i % 2 ? $this->admin : $this->member, $this->topic, "Reply number {$i} ".uniqid());
        }

        // Search indexing is queued for forum elements; index the fixtures now so search has them.
        foreach (Post::find()->topicId($this->topic->id)->all() as $post) {
            Search::indexElementAttributes($post);
        }

        Search::indexElementAttributes($this->topic);

        $this->lastPost = Post::find()->topicId($this->topic->id)->orderBy('reunion_posts.position', 'desc')->one();
        $this->topic = $this->freshTopic($this->topic->id);

        if ($edition === 'pro') {
            // The last reply is the member's, so the admin reacts and reports (nobody can report their own).
            $this->reunion()->reactions->toggle($this->lastPost, $this->admin, 'like');
            $this->reunion()->reports->report($this->lastPost, $this->admin, 'spam', 'screen report');
        }
    };
});

function screenOk(TestResponse $response, string $marker): TestResponse
{
    $response->assertOk();

    foreach (['Twig Runtime Error', 'Internal Server Error', 'An error occurred while processing your request'] as $bad) {
        $response->assertDontSee($bad, false);
    }

    return $response->assertSee($marker, false);
}

// Control panel
// -------------------------------------------------------------------------

it('renders every control panel screen for the admin', function (string $edition) {
    ($this->fixture)($edition);
    $pro = $edition === 'pro';
    $this->actingAs($this->admin);

    screenOk($this->get(cp_url('reunion/topics')), 'Topics');
    screenOk($this->get(cp_url('reunion/posts')), 'Posts');
    screenOk($this->get(cp_url('reunion/topics/'.$this->topic->id)), 'Screen check topic');
    screenOk($this->get(cp_url('reunion/topics/'.$this->topic->id.'?page=1')), 'Reply number');
    screenOk($this->get(cp_url('reunion/forums')), 'Screen forum');
    screenOk($this->get(cp_url('reunion/forums?audit=1')), 'Counters');
    screenOk($this->get(cp_url('reunion/forums/new')), 'Who can read it');
    screenOk($this->get(cp_url('reunion/forums/'.$this->forum->id)), 'Screen forum');
    screenOk($this->get(cp_url('reunion/members')), 'Banned');
    screenOk($this->get(cp_url('reunion/members?q=scrmem')), 'scrmember');
    screenOk($this->get(cp_url('reunion/reports')), $pro ? 'screen report' : 'Reunion Pro feature');
    screenOk($this->get(cp_url('reunion/analytics')), $pro ? 'Posts per day' : 'Reunion Pro feature');
    screenOk($this->get(cp_url('reunion/analytics?days=90')), $pro ? 'Busiest forums' : 'Reunion Pro feature');

    $this->get(cp_url('reunion'))->assertRedirect();
    $this->get(cp_url('reunion/settings'))->assertRedirect(cp_url('settings/plugins/reunion'));
    screenOk($this->get(cp_url('settings/plugins/reunion')), 'Akismet');
    screenOk($this->get(cp_url('users/'.$this->member->id.'/permissions')), 'Screen forum');
})->with('editions');

it('serves the element index for every source', function (string $edition) {
    ($this->fixture)($edition);
    $this->actingAs($this->admin);

    foreach ([[Topic::class, ['*', 'forum:'.$this->forum->uid]], [Post::class, ['*', 'held', 'spam']]] as [$type, $sources]) {
        foreach ($sources as $source) {
            $response = $this->postJson(cp_url('actions/element-indexes/get-elements'), [
                'elementType' => $type,
                'source' => $source,
                'context' => 'index',
                'viewState' => ['mode' => 'table', 'static' => 'false'],
            ]);

            expect($response->status())->toBe(200, "{$type} / {$source}: ".substr((string) $response->getContent(), 0, 300));
        }
    }
})->with('editions');

it('shows a forum moderator the moderation screens, and a member none of them', function () {
    ($this->fixture)('pro');

    // Into the control panel at all takes Craft's own permissions; moderating comes from the forum.
    $this->actingAs($this->permit($this->moderator, ['accessCp', 'accessPlugin-reunion', Access::moderatePermission($this->forum)]));
    screenOk($this->get(cp_url('reunion/topics')), 'Topics');
    screenOk($this->get(cp_url('reunion/topics/'.$this->topic->id)), 'Screen check topic');
    screenOk($this->get(cp_url('reunion/members')), 'Banned');
    $this->get(cp_url('reunion/forums'))->assertForbidden();

    $outsider = $this->makeUser('scroutsider', ['accessCp', 'accessPlugin-reunion']);
    $this->actingAs($outsider);
    // The CP scopes topic queries to the forums a user moderates, so for a non-moderator the
    // topic isn't there at all.
    $this->get(cp_url('reunion/topics/'.$this->topic->id))->assertNotFound();
    $this->get(cp_url('reunion/members'))->assertForbidden();
    $this->get(cp_url('reunion/topics'))->assertForbidden();
});

// Front end
// -------------------------------------------------------------------------

it('renders every front-end page for the admin', function (string $edition) {
    ($this->fixture)($edition);
    $pro = $edition === 'pro';
    $topicUrl = '/forums/t/'.$this->topic->id.'/'.$this->topic->slug;
    $this->actingAs($this->admin);

    screenOk($this->get('/forums'), 'Screen category');
    screenOk($this->get('/forums/f/'.$this->category->slug), 'Screen forum');
    screenOk($this->get('/forums/f/'.$this->forum->slug), 'Screen check topic');
    screenOk($this->get($topicUrl), 'Hello <strong>screens</strong>');
    screenOk($this->get($topicUrl.'?page=2'), 'Reply number');
    screenOk($this->get($topicUrl), 'reunion-modbar');
    expect(str_contains((string) $this->get($topicUrl)->getContent(), 'Does it render?'))->toBe($pro);
    screenOk($this->get($topicUrl.'?quote='.$this->topic->getFirstPost()->id), '&gt; **@');

    $this->get('/forums/t/'.$this->topic->id.'/not-the-slug')->assertStatus(301);
    $this->get('/forums/t/'.$this->topic->id.'?unread=1')->assertStatus(302);
    $permalink = $this->get('/forums/post/'.$this->lastPost->id)->assertStatus(302);
    expect((string) $permalink->headers->get('Location'))->toContain('page=2#post-'.$this->lastPost->id);

    screenOk($this->get('/forums/new?forum='.$this->forum->slug), 'Start a topic');
    expect(str_contains((string) $this->get('/forums/new?forum='.$this->forum->slug)->getContent(), 'Add a poll'))->toBe($pro);
    screenOk($this->get('/forums/edit/'.$this->lastPost->id), 'Edit post');
    screenOk($this->get('/forums/u/'.$this->admin->username), 'Your forum settings');
    screenOk($this->get('/forums/u/'.$this->member->username), '@'.$this->member->username);
    screenOk($this->get('/forums/search?q=Screen'), 'Search');
    screenOk($this->get('/forums/search'), 'Search');
    screenOk($this->get('/forums/unsubscribe?u=1&t=t1&ru=x'), 'isn’t valid');

    $url = (string) $this->reunion()->subscriptions->unsubscribeUrl((int) $this->member->id, 't'.$this->topic->id);
    screenOk($this->get(parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY)), 'Stop emails about');

    if ($pro) {
        screenOk($this->get('/forums/t/'.$this->topic->id.'?page=2'), 'reunion-reaction');
    }

    $this->get('/forums/f/no-such-forum-here')->assertNotFound();
})->with('editions');

it('renders the front end for a guest, and asks them to sign in to post', function (string $edition) {
    ($this->fixture)($edition);

    screenOk($this->get('/forums'), 'Screen category');
    screenOk($this->get('/forums/f/'.$this->forum->slug), 'Sign in to post');
    screenOk($this->get('/forums/t/'.$this->topic->id), 'to reply');
    screenOk($this->get('/forums/u/'.$this->member->username), 'Recent posts');
    screenOk($this->get('/forums/search?q=Reply'), 'Reply number');

    $this->get('/forums/new')->assertRedirect();
    expect((string) $this->get('/forums')->getContent())->toMatch('/href="[^"]*reunion\.css[^"]*"/');

    $this->get('/forums/t/'.$this->topic->id)->assertDontSee('reunion-modbar', false);
})->with('editions');

it('renders the front end for a member and a forum moderator', function (string $edition) {
    ($this->fixture)($edition);
    $topicUrl = '/forums/t/'.$this->topic->id;
    $outsider = $this->makeUser('scrreader');

    $this->actingAs($outsider);
    screenOk($this->get($topicUrl), 'Screen check topic')->assertDontSee('reunion-modbar', false);
    screenOk($this->get('/forums/new?forum='.$this->forum->slug), 'Start a topic');
    screenOk($this->get('/forums/u/'.$outsider->username), 'Your forum settings');
    $this->get('/forums/edit/'.$this->lastPost->id)->assertForbidden();

    $this->actingAs($this->moderator);
    screenOk($this->get($topicUrl), 'reunion-modbar');
    screenOk($this->get('/forums/edit/'.$this->lastPost->id), 'Edit post');
})->with('editions');
