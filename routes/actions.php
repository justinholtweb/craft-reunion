<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use JustinHoltWeb\Reunion\Http\Controllers\Site\ModerateController;
use JustinHoltWeb\Reunion\Http\Controllers\Site\PostController;

// Reunion 5's action paths, unchanged: `actions/reunion/post/<action>` and
// `actions/reunion/moderate/<action>`, so a site's own forms (`actionInput('reunion/post/reply')`)
// keep working.
//
// Craft registers this file twice: under the CP action prefix (`auth` + `can:accessCp`) and under
// the site action prefix with only the `craft` + `craft.web` middleware — public. Neither prefix
// is trusted here: every action requires a signed-in user itself, and asks `Services\Access`
// (through the service it calls) whether this member may do this to this element. CSRF is
// checked by the `web` group before any of it runs. POST only, as in Reunion 5.

Route::post('post/start-topic', [PostController::class, 'startTopic'])->name('reunion.actions.post.start-topic');
Route::post('post/reply', [PostController::class, 'reply'])->name('reunion.actions.post.reply');
Route::post('post/edit', [PostController::class, 'edit'])->name('reunion.actions.post.edit');
Route::post('post/delete', [PostController::class, 'delete'])->name('reunion.actions.post.delete');
Route::post('post/subscribe', [PostController::class, 'subscribe'])->name('reunion.actions.post.subscribe');
Route::post('post/favourite', [PostController::class, 'favourite'])->name('reunion.actions.post.favourite');
Route::post('post/preferences', [PostController::class, 'preferences'])->name('reunion.actions.post.preferences');
Route::post('post/report', [PostController::class, 'report'])->name('reunion.actions.post.report');
Route::post('post/react', [PostController::class, 'react'])->name('reunion.actions.post.react');
Route::post('post/vote', [PostController::class, 'vote'])->name('reunion.actions.post.vote');
Route::post('post/accept', [PostController::class, 'accept'])->name('reunion.actions.post.accept');

Route::post('moderate/state', [ModerateController::class, 'state'])->name('reunion.actions.moderate.state');
Route::post('moderate/close', [ModerateController::class, 'close'])->name('reunion.actions.moderate.close');
Route::post('moderate/stick', [ModerateController::class, 'stick'])->name('reunion.actions.moderate.stick');
Route::post('moderate/move', [ModerateController::class, 'move'])->name('reunion.actions.moderate.move');
Route::post('moderate/trash', [ModerateController::class, 'trash'])->name('reunion.actions.moderate.trash');
Route::post('moderate/restore', [ModerateController::class, 'restore'])->name('reunion.actions.moderate.restore');
Route::post('moderate/ban', [ModerateController::class, 'ban'])->name('reunion.actions.moderate.ban');
Route::post('moderate/unban', [ModerateController::class, 'unban'])->name('reunion.actions.moderate.unban');
Route::post('moderate/trust', [ModerateController::class, 'trust'])->name('reunion.actions.moderate.trust');
Route::post('moderate/merge', [ModerateController::class, 'merge'])->name('reunion.actions.moderate.merge');
Route::post('moderate/split', [ModerateController::class, 'split'])->name('reunion.actions.moderate.split');
Route::post('moderate/resolve-report', [ModerateController::class, 'resolveReport'])->name('reunion.actions.moderate.resolve-report');
