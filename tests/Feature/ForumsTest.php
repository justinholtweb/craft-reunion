<?php

declare(strict_types=1);

use CraftCms\Cms\Support\Facades\ProjectConfig;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Support\Table;

it('installs with a category and a forum, and every class loads', function () {
    $handles = array_map(fn (Forum $f) => $f->handle, $this->reunion()->forums->getAllForums());
    expect($handles)->toBe(['community', 'general']);

    $base = dirname(__DIR__, 2).'/src';
    $bad = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $class = 'JustinHoltWeb\\Reunion\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), strlen($base) + 1));

        try {
            if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
                $bad[] = $class;
            }
        } catch (Throwable $e) {
            $bad[] = $class.': '.$e->getMessage();
        }
    }

    // Signature clashes with Craft's base classes are fatal at autoload.
    expect($bad)->toBe([]);
});

it('mirrors project config into rows, with the tree in order', function () {
    $w = $this->world();
    $forums = $this->reunion()->forums;

    expect($w['general']->parentId)->toBe($w['category']->id)
        ->and($w['sub']->parentId)->toBe($w['general']->id);

    $expected = [(int) $w['category']->id, (int) $w['general']->id, (int) $w['sub']->id];
    sort($expected);
    expect($forums->getChainIds((int) $w['sub']->id))->toBe($expected)
        ->and($forums->getSubtreeIds((int) $w['general']->id))->toBe([(int) $w['general']->id, (int) $w['sub']->id]);
});

it('keeps counters out of project config', function () {
    $w = $this->world();
    $config = ProjectConfig::get('reunion.forums.'.$w['general']->uid);

    expect($config)->toBeArray()
        ->and($config['handle'])->toBe('general')
        ->and($config)->not->toHaveKey('topicCount');
});

it('refuses a duplicate handle and a forum inside itself', function () {
    $w = $this->world();

    $dupe = new Forum;
    $dupe->name = 'X';
    $dupe->handle = 'general';
    $dupe->slug = 'x2';
    expect($this->reunion()->forums->saveForum($dupe))->toBeFalse()
        ->and($dupe->hasErrors('handle'))->toBeTrue();

    $moved = clone $w['general'];
    $moved->parentId = $w['sub']->id;
    expect($moved->validate())->toBeFalse()
        ->and($moved->hasErrors('parentId'))->toBeTrue();
});

it('refuses to delete a forum with topics, and deletes an empty one', function () {
    $w = $this->world();
    $this->start($w['alice'], $w['general'], 'Keeps the forum');

    expect(fn () => $this->reunion()->forums->deleteForum($this->reunion()->forums->getForumById($w['general']->id)))
        ->toThrow(RuntimeException::class);

    $empty = $this->makeForum('empty');
    $this->reunion()->forums->deleteForum($empty);
    $this->resetServices();

    expect($this->reunion()->forums->getForumByHandle('empty'))->toBeNull()
        ->and(DB::table(Table::FORUMS)->where('handle', 'empty')->exists())->toBeFalse();
});

it('keeps a forum another environment deleted while it still has topics', function () {
    $w = $this->world();
    $this->start($w['alice'], $w['other'], 'Still here');

    ProjectConfig::remove('reunion.forums.'.$w['other']->uid);
    $this->resetServices();

    $row = $this->forumRow((int) $w['other']->id);
    expect($row)->not->toBe([])
        ->and((bool) $row['enabled'])->toBeFalse();
});
