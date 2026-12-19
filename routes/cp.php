<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Http\Controllers\Cp\CpController;
use JustinHoltWeb\Reunion\Http\Controllers\Cp\ForumsController;
use JustinHoltWeb\Reunion\Services\Access;

use function CraftCms\Cms\cp_url;

// The CP group already applies `auth`, `can:accessCp` and the cpTrigger prefix. Craft only hides
// the nav item from users without access to Reunion, so every route checks it, as every Reunion 5
// controller did. Moderator checks aren't permissions (they come from per-forum permissions through
// Services\Access), so the controllers make those; plain permissions are middleware here.
//
// Writes from the topic, member and report screens go to the moderation endpoints in
// routes/actions.php (`actions/reunion/moderate/*`), which check access per element.

Route::middleware('can:accessPlugin-reunion')->group(function () {
    Route::get('reunion', [CpController::class, 'index'])->name('reunion');

    // Craft's own element index, for moderators (CpController checks).
    Route::get('reunion/topics', [CpController::class, 'topics'])
        ->defaults('elementType', Topic::class)
        ->name('reunion.topics');
    Route::get('reunion/posts', [CpController::class, 'posts'])
        ->defaults('elementType', Post::class)
        ->name('reunion.posts');

    // A topic with its posts and moderation tools; Topic::cpEditUrl() and Post::cpEditUrl() land here.
    Route::get('reunion/topics/{topicId}', [CpController::class, 'topic'])
        ->whereNumber('topicId')
        ->name('reunion.topics.view');

    // Moderators or `reunion:manageMembers` (CpController checks).
    Route::get('reunion/members', [CpController::class, 'members'])->name('reunion.members');

    // Pro; on Lite they show what Pro adds.
    Route::get('reunion/reports', [CpController::class, 'reports'])->name('reunion.reports');
    Route::get('reunion/analytics', [CpController::class, 'analytics'])
        ->middleware('can:'.Access::PERMISSION_VIEW_ANALYTICS)
        ->name('reunion.analytics');

    // Forums are project config: writes also need allowAdminChanges (ForumsController checks).
    Route::middleware('can:'.Access::PERMISSION_MANAGE_FORUMS)->group(function () {
        Route::get('reunion/forums', [ForumsController::class, 'index'])->name('reunion.forums');
        Route::get('reunion/forums/new', [ForumsController::class, 'create'])->name('reunion.forums.create');
        Route::post('reunion/forums', [ForumsController::class, 'save'])->name('reunion.forums.save');
        Route::post('reunion/forums/reorder', [ForumsController::class, 'reorder'])->name('reunion.forums.reorder');
        Route::post('reunion/forums/recount', [ForumsController::class, 'recount'])->name('reunion.forums.recount');
        Route::get('reunion/forums/{forumId}', [ForumsController::class, 'edit'])->whereNumber('forumId')->name('reunion.forums.edit');
        Route::delete('reunion/forums/{forumId}', [ForumsController::class, 'destroy'])->whereNumber('forumId')->name('reunion.forums.destroy');
    });

    // Reunion 5's own settings screen lived here; Craft's plugin settings screen replaces it.
    Route::get('reunion/settings', fn () => redirect(cp_url('settings/plugins/reunion')))->name('reunion.settings');
});
