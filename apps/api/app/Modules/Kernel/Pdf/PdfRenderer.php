<?php

namespace App\Modules\Kernel\Pdf;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Makes a PDF from a Typst template (https://typst.app/docs) and data. Typst shapes Arabic, sets it from right to left and
 * mixes it with Latin text by itself, and the fonts come from resources/pdf/fonts, so a PDF looks the same everywhere.
 *
 *     $pdf = $this->pdf->render(__DIR__.'/../resources/pdf/invoice.typ', ['number' => 'INV-0042', ...], ['logo.png' => $bytes]);
 *
 * The template reads its data with `#let data = json("data.json")` and a file by its name. What people typed belongs in the
 * data and never in the template: there it is text, whatever it says. The template sees only its own folder.
 */
final class PdfRenderer
{
    /**
     * @param  string  $template  path of the .typ file, one that belongs to the code
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $files  content by file name
     * @return string the PDF
     */
    public function render(string $template, array $data, array $files = []): string
    {
        foreach (array_keys($files) as $name) {
            if (preg_match('/^[a-z0-9_-]+\.[a-z0-9]+$/', $name) !== 1 || in_array($name, ['main.typ', 'data.json'], true)) {
                throw new InvalidArgumentException("A PDF cannot use a file called [{$name}].");
            }
        }

        $folder = sys_get_temp_dir().'/pdf-'.Str::random(24);
        File::makeDirectory($folder, 0700);

        try {
            File::copy($template, "{$folder}/main.typ");
            File::put("{$folder}/data.json", json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            foreach ($files as $name => $content) {
                File::put("{$folder}/{$name}", $content);
            }

            return $this->compile($folder);
        } finally {
            File::deleteDirectory($folder);
        }
    }

    private function compile(string $folder): string
    {
        try {
            $result = Process::path($folder)->timeout((int) config('kernel.pdf.timeout'))->run([
                (string) config('kernel.pdf.typst'), 'compile', '--root', $folder, '--ignore-system-fonts',
                '--font-path', resource_path('pdf/fonts'), 'main.typ', 'out.pdf',
            ]);
        } catch (ProcessTimedOutException) {
            // Without the exception itself: nothing of the document belongs in the error log.
            throw new RuntimeException('Making a PDF took too long.');
        }

        if (! $result->successful() || ! File::exists("{$folder}/out.pdf")) {
            // Only the first line and where it was: the rest repeats the source.
            preg_match('/^error: [^\n]*/m', $result->errorOutput(), $error);
            throw new RuntimeException('Typst made no PDF (exit '.($result->exitCode() ?? '?').'). '.Str::limit($error[0] ?? '', 300));
        }

        return File::get("{$folder}/out.pdf");
    }
}
