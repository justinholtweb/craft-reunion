<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Reunion\Http\Controllers\Site\ForumController;
use JustinHoltWeb\Reunion\Reunion;

// The shipped front end, under the `forumPath` setting (Reunion 5's `registerSiteRoutes()`). An
// empty forum path turns the front end off: nothing is registered, so every forum URL is Craft's
// own 404 (or whatever the site routes there).
//
// The single-letter prefixes mean no forum slug can ever collide with a topic or profile URL.
// These routes are in the `craft` middleware group, so they match relative to each site's base
// path (`StripSiteBasePath`), as Reunion 5's site URL rules did. With `route:cache`, a changed
// forum path needs the cache rebuilt.

$base = Reunion::getInstance()->getSettings()->getForumPath();

if ($base === '') {
    return;
}

Route::get($base, [ForumController::class, 'index'])->name('reunion.index');
Route::get($base.'/f/{slug}', [ForumController::class, 'forum'])->where('slug', '[a-z0-9\-]+')->name('reunion.forum');
Route::get($base.'/t/{topicId}', [ForumController::class, 'topic'])->whereNumber('topicId')->name('reunion.topic');
Route::get($base.'/t/{topicId}/{slug}', [ForumController::class, 'topic'])->whereNumber('topicId')->where('slug', '[^/]*')->name('reunion.topic.slug');
Route::get($base.'/post/{postId}', [ForumController::class, 'post'])->whereNumber('postId')->name('reunion.post');
Route::get($base.'/u/{username}', [ForumController::class, 'profile'])->where('username', '[^/]+')->name('reunion.profile');
Route::get($base.'/search', [ForumController::class, 'search'])->name('reunion.search');
Route::get($base.'/new', [ForumController::class, 'newTopic'])->name('reunion.new');
Route::get($base.'/edit/{postId}', [ForumController::class, 'editPost'])->whereNumber('postId')->name('reunion.edit');
// GET shows the confirmation, POST (the same URL, CSRF-checked) applies it.
Route::match(['get', 'post'], $base.'/unsubscribe', [ForumController::class, 'unsubscribe'])->name('reunion.unsubscribe');
