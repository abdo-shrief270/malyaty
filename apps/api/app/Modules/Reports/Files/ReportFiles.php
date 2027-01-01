<?php

namespace App\Modules\Reports\Files;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** The reports that can be saved as files. A module adds its own in its service provider. */
final class ReportFiles
{
    public const string CUSTOM = 'custom';

    /** @var array<string, class-string<ReportFile>> */
    private array $files = [self::CUSTOM => CustomReportFile::class];

    public function __construct(private readonly Container $app) {}

    /** @param  class-string<ReportFile>  $file */
    public function register(string $key, string $file): void
    {
        if (isset($this->files[$key])) {
            throw new InvalidArgumentException("There is a report file [{$key}] already.");
        }
        $this->files[$key] = $file;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->files);
    }

    public function get(string $key): ReportFile
    {
        return $this->app->make($this->files[$key] ?? throw new InvalidArgumentException("There is no report file [{$key}]."));
    }
}
