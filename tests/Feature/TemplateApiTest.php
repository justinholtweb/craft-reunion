<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use JustinHoltWeb\Reunion\Services\Spam;
use JustinHoltWeb\Reunion\Variables\ReunionVariable;

use function CraftCms\Cms\renderString;

/*
 | `craft.reunion` / the `reunion` global: gated to the current user, and the same object for
 | Twig and Blade.
 */

it('gates topics() and forum() to the current (guest) user', function () {
    $w = $this->world();
    $secret = $this->start($w['alice'], $w['private'], 'Secret plans', 'Only for the group')->topic;
    $open = $this->start($w['alice'], $w['general'], 'Open plans')->topic;
    $variable = new ReunionVariable;

    $ids = array_map('intval', $variable->topics()->ids());
    expect($ids)->not->toContain((int) $secret->id)
        ->and($ids)->toContain((int) $open->id)
        ->and($variable->forum($w['private']->handle))->toBeNull()
        ->and($variable->forum($w['general']->handle))->not->toBeNull();
});

it('shows a permitted member what a guest can’t see', function () {
    $w = $this->world();
    $secret = $this->start($w['alice'], $w['private'], 'Secret plans', 'Only for the group')->topic;
    $this->actingAs($w['alice']);
    $variable = new ReunionVariable;

    expect(array_map('intval', $variable->topics()->ids()))->toContain((int) $secret->id)
        ->and($variable->forum($w['private']->handle))->not->toBeNull();
});

it('carries the stamp and honeypot in formFields(), and builds forum URLs', function () {
    $variable = new ReunionVariable;
    $fields = (string) $variable->formFields();

    expect($fields)->toContain(Spam::STAMP_FIELD)
        ->toContain($this->reunion()->getSettings()->getHoneypotField())
        ->and($variable->url('search'))->toEndWith('/forums/search');
});

it('is reachable from Twig, as craft.reunion and the reunion global', function () {
    expect(renderString('{{ craft.reunion.url("search") }}|{{ reunion.url("search") }}|{{ reunion.isPro ? "pro" : "lite" }}'))
        ->toBe('https://localhost/forums/search|https://localhost/forums/search|pro');
});

it('is reachable from Blade as $reunion', function () {
    expect(Blade::render('{{ $reunion->url("search") }}|{{ $reunion->isPro() ? "pro" : "lite" }}'))
        ->toBe('https://localhost/forums/search|pro');
});
