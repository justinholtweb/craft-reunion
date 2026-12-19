<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use JustinHoltWeb\Reunion\Models\Settings;

/*
 | The screen every upload passes before anything is stored. Storing needs a real volume, which
 | the in-memory suite doesn't have; the live harness covers that.
 */

function reunionUpload(string $contents, string $name, string $mime): UploadedFile
{
    $tmp = tempnam(sys_get_temp_dir(), 'rch');
    file_put_contents($tmp, $contents);

    return new UploadedFile($tmp, $name, $mime, UPLOAD_ERR_OK, true);
}

it('never allows scriptable extensions, whatever the setting says', function () {
    $settings = new Settings(['attachmentExtensions' => 'jpg,php,svg,html,PHTML,.png,js,phar']);

    expect($settings->getAttachmentExtensions())->toBe(['jpg', 'png']);
});

it('refuses a PHP file named .jpg', function () {
    $file = reunionUpload("<?php echo 'pwned';", 'photo.jpg', 'image/jpeg');

    expect($this->reunion()->attachments->validateFiles([$file]))->not->toBe([]);
});

it('refuses an extension that isn’t allowed, and an oversized file', function () {
    $this->settings(['attachmentMaxKb' => 1]);

    expect($this->reunion()->attachments->validateFiles([reunionUpload('<?php', 'shell.php', 'text/plain')]))->not->toBe([])
        ->and($this->reunion()->attachments->validateFiles([reunionUpload(str_repeat('a', 4096), 'big.txt', 'text/plain')]))->not->toBe([]);
});

it('passes a real PNG', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'rch');
    $image = imagecreatetruecolor(2, 2);
    imagepng($image, $tmp);
    $file = new UploadedFile($tmp, 'ok.png', 'image/png', UPLOAD_ERR_OK, true);

    expect($this->reunion()->attachments->validateFiles([$file]))->toBe([]);
});

it('refuses too many files', function () {
    $this->settings(['attachmentMaxFiles' => 1]);
    $file = reunionUpload('hello', 'a.txt', 'text/plain');

    expect($this->reunion()->attachments->validateFiles([$file, $file]))->not->toBe([]);
});

it('is unavailable without a volume, even on Pro', function () {
    $this->settings(['attachmentVolumeUid' => null]);

    expect($this->reunion()->attachments->isAvailable())->toBeFalse();
});
