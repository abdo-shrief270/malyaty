<?php

use App\Modules\Kernel\Pdf\PdfRenderer;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->template = __DIR__.'/Fixtures/pdf/letter.typ';
    $this->pdf = app(PdfRenderer::class);
});

it('makes a PDF in Arabic and in English, with an image', function (string $lang, string $text) {
    $dot = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

    $pdf = $this->pdf->render($this->template, ['lang' => $lang, 'text' => $text, 'logo' => 'logo.png'], ['logo.png' => $dot]);

    expect($pdf)->toStartWith('%PDF-')->toContain('Cairo');
})->with([['ar', 'فاتورة رقم 42 من Studio Nour'], ['en', 'Invoice 42']]);

it('takes what people typed as text, whatever it says', function () {
    $typed = '#panic("run") #read("/etc/passwd") $x$ *a* "\\';

    expect($this->pdf->render($this->template, ['lang' => 'en', 'text' => $typed]))->toStartWith('%PDF-');
});

it('says what went wrong without the text of the document, and leaves nothing behind', function () {
    $before = File::glob(sys_get_temp_dir().'/pdf-*');

    expect(fn () => $this->pdf->render($this->template, ['lang' => 'en', 'text' => 'secret', 'logo' => 'missing.png']))
        ->toThrow(function (RuntimeException $e) {
            expect($e->getMessage())->toContain('Typst made no PDF')->not->toContain('secret');
        });
    expect(File::glob(sys_get_temp_dir().'/pdf-*'))->toBe($before);
});

it('refuses a file name that leaves its folder or takes the place of another', function (string $name) {
    $this->pdf->render($this->template, ['lang' => 'en', 'text' => ''], [$name => '']);
})->with(['../x.png', 'main.typ', 'data.json', 'a/b.png'])->throws(InvalidArgumentException::class);
