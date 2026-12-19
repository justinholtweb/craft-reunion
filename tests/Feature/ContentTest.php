<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Support\Table;

/*
 | Every post body is hostile. Reunion 6 renders Markdown with league/commonmark
 | (`html_input: escape`) and then an allowlist sanitizer, so HTML a member types shows as text —
 | where Reunion 5 let the allowlisted part of it through as markup. The security assertions are
 | Reunion 5's, unchanged: no markup that can run script, load content or restyle the page.
 */

dataset('payloads', [
    '<script>alert(1)</script>',
    '<img src=x onerror=alert(1)>',
    '[click](javascript:alert(1))',
    '<a href="javascript:alert(1)">x</a>',
    '<a href="JaVaScRiPt:alert(1)">x</a>',
    '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>',
    '<iframe src="https://evil.example"></iframe>',
    '<svg onload=alert(1)>',
    '<p style="position:fixed;top:0">overlay</p>',
    '<div onclick="alert(1)">x</div>',
    '<form action="https://evil.example"><input name=pw></form>',
    '<object data="x"></object><embed src="x">',
    '<math><mi xlink:href="javascript:alert(1)">x</mi></math>',
    '"><script>alert(1)</script>',
    '<a href="https://ok.example" onmouseover="alert(1)">ok</a>',
    '<base href="https://evil.example/">',
    '<meta http-equiv="refresh" content="0;url=https://evil.example">',
    '<style>body{display:none}</style>',
    '![x](javascript:alert(1))',
    '<a href="&#106;avascript:alert(1)">x</a>',
    // Markdown-only routes to the same places.
    '[x](JaVaScRiPt:alert(1))',
    '[x](data:text/html;base64,PHNjcmlwdD4=)',
    '<javascript:alert(1)>',
    '[x](vbscript:msgbox(1))',
]);

it('neutralises the payload', function (string $payload) {
    $this->settings(['allowImages' => true]);   // the wider allowlist: images on is the riskier one

    foreach ([true, false] as $images) {
        $this->settings(['allowImages' => $images]);
        $html = strtolower($this->reunion()->content->render($payload));

        // Only markup matters: "javascript:" left as visible text is harmless.
        preg_match_all('/<[^>]*>/', $html, $m);
        $tags = implode(' ', $m[0]);

        foreach (['<script', 'onerror', 'onload', 'onclick', 'onmouseover', 'javascript:', 'vbscript:', 'data:text', '<iframe', '<svg', 'style=', '<style', '<form', '<input', '<object', '<embed', '<base', '<meta', '<math'] as $needle) {
            expect($tags)->not->toContain($needle);
        }
    }
})->with('payloads');

it('shows member-typed HTML as text rather than markup', function () {
    // Reunion 5 kept allowlisted inline HTML (`<b>`, a safe `<a>`) as markup; 6 escapes all of it.
    $html = $this->reunion()->content->render('<b>bold</b> and <a href="https://ok.example">ok</a>');

    expect($html)->toContain('&lt;b&gt;bold&lt;/b&gt;')
        ->and($html)->not->toContain('<b>')
        ->and($html)->not->toContain('<a ');
});

it('keeps safe Markdown', function () {
    $html = $this->reunion()->content->render("**b** *i* `c`\n\n> quote\n\n- one\n- two\n\n[link](https://example.com)\n\n~~gone~~");

    expect($html)->toContain('<strong>b</strong>')
        ->toContain('<em>i</em>')
        ->toContain('<code>c</code>')
        ->toContain('<blockquote>')
        ->toContain('<li>one</li>')
        ->toContain('href="https://example.com"')
        ->toContain('<del>gone</del>');
});

it('marks links rel="nofollow ugc noopener", autolinks included', function () {
    $content = $this->reunion()->content;

    expect($content->render('[x](https://example.com)'))->toContain('rel="nofollow ugc noopener"')
        ->and($content->render('see https://example.com/page'))->toContain('rel="nofollow ugc noopener"');
});

it('demotes h1 and h2 to h3 and h4', function () {
    $content = $this->reunion()->content;

    expect($content->render("# Big\n\n## Less"))->toContain('<h3>Big</h3>')
        ->and($content->render('## Less'))->toContain('<h4>Less</h4>');
});

it('strips images by default, and allows them over https only when switched on', function () {
    $content = $this->reunion()->content;
    expect($content->render('![a](https://example.com/a.png)'))->not->toContain('<img');

    $this->settings(['allowImages' => true]);
    expect($content->render('![a](https://example.com/a.png)'))->toContain('<img')
        ->and($content->render('![a](http://example.com/a.png)'))->not->toContain('<img')
        ->and($content->render('![a](/relative.png)'))->not->toContain('<img')
        ->and($content->render('![a](data:image/png;base64,iVBORw0KGgo=)'))->not->toContain('<img');
});

it('links mentions of known users only, and never inside code', function () {
    $w = $this->world();
    $content = $this->reunion()->content;
    $html = $content->render('Hi @'.$w['alice']->username.' and @nobody_here_xyz');

    expect($html)->toContain('/forums/u/'.$w['alice']->username)
        ->and($html)->not->toContain('nobody_here_xyz"')
        ->and($content->render('`@'.$w['alice']->username.'`'))->not->toContain('<a ')
        ->and($content->render("```\n@".$w['alice']->username."\n```"))->not->toContain('<a ');
});

it('re-renders stored HTML on read when the pipeline version moves on', function () {
    $w = $this->world();
    $r = $this->start($w['alice'], $w['sub'], 'First topic in sub', 'Hello **world**');

    DB::table(Table::POSTS)->where('id', $r->post->id)->update(['bodyHtml' => '<script>x</script>', 'purifierVersion' => 0]);
    $body = (string) $this->freshPost($r->post->id)->getBody();

    expect($body)->not->toContain('<script')
        ->and($body)->toContain('<strong>world</strong>');
});

it('keeps titles plain text, one line and capped', function () {
    $this->settings(['maxTitleLength' => 20]);
    $title = $this->reunion()->content->cleanTitle("<b>Bold</b>\nline two and much more text here");

    expect($title)->not->toContain("\n")
        ->and(mb_strlen($title))->toBeLessThanOrEqual(20);
});

it('survives absurd nesting without recursing', function () {
    $html = $this->reunion()->content->render(str_repeat('>', 2000).' deep');

    expect($html)->toContain('deep');
});
