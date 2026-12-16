<?php

declare(strict_types=1);

namespace Rimba\Base\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Finder\Finder;

#[Description('Read and display all PHP files recursively and save them to quick.md')]
#[Signature('rimba:quick-md {folder : The path to the folder}')]
class QuickMdPkg extends Command
{
    private const MAX_FILE_SIZE_BYTES = 512000; // 500 KB

    public function handle(): int
    {
        $folder = $this->argument('folder');
        $rootPath = base_path($folder);

        if (! File::isDirectory($rootPath)) {
            $this->error('Directory does not exist: '.$rootPath);

            return self::FAILURE;
        }

        $directories = File::directories($rootPath);
        // dd($directories);
        foreach ($directories as $directory) {
            $folderName = basename($directory);
            $this->info('Processing: '.$folderName);

            $outputFile = $rootPath.DIRECTORY_SEPARATOR.'quick_'.$folderName.'.md';
            $handle = fopen($outputFile, 'wb');

            if ($handle === false) {
                $this->error('Unable to open file for writing: '.$outputFile);

                return self::FAILURE;
            }

            fwrite($handle, "# {$folderName}\n\n");
            fwrite($handle, '*Generated: '.now()->toDateTimeString().'* '.config('app.timezone')."\n\n");

            $count = 0;
            $skipped = 0;
            $dependencies = [];

            /*
             * Current Rimba package namespace.
             *
             * Example:
             *   Base  -> Rimba\Base
             *   Kerja -> Rimba\Kerja
             *   Jawat -> Rimba\Jawat
             */
            $packageRoot = 'Rimba\\'.Str::studly($folderName);

            $finder = (new Finder)
                ->files()
                ->in($directory)
                ->name('*.php')
                ->exclude(['vendor', 'node_modules', 'storage', '.git'])
                ->sortByName();

            foreach ($finder as $file) {
                if ($file->getSize() > self::MAX_FILE_SIZE_BYTES) {
                    $skipped++;
                    $this->warn("Skipped large file ({$file->getRelativePathname()}): ".number_format($file->getSize() / 1024, 1).' KB');

                    continue;
                }

                $count++;
                $contents = File::get($file->getRealPath());

                /*
                 * Extract imported classes.
                 */
                preg_match_all('/^use\s+([^;]+);/mi', $contents, $matches);

                foreach ($matches[1] as $class) {
                    $class = trim($class);

                    if (
                        str_starts_with($class, 'Illuminate\\') ||
                        str_starts_with($class, 'Filament\\')
                    ) {
                        continue;
                    }

                    $parts = explode('\\', $class);

                    if (count($parts) < 2) {
                        continue;
                    }

                    $dependency = $parts[0].'\\'.$parts[1];

                    if ($dependency === $packageRoot) {
                        continue;
                    }

                    $dependencies[] = $dependency;
                }

                fwrite($handle, "## {$file->getRelativePathname()}\n\n");
                fwrite($handle, "```php\n");
                fwrite($handle, $contents);
                fwrite($handle, "\n```\n\n");

                unset($contents);
            }

            $dependencies = array_values(array_unique($dependencies));
            sort($dependencies);

            fwrite($handle, "\n---\n\n");
            fwrite($handle, "# Dependencies\n\n");
            fwrite($handle, "```php\n");
            fwrite($handle, var_export($dependencies, true));
            fwrite($handle, "\n```\n");

            fclose($handle);

            $summary = sprintf(
                'Saved %d files to quick_%s.md (%d dependencies)',
                $count,
                $folderName,
                count($dependencies)
            );

            if ($skipped > 0) {
                $summary .= " [Skipped {$skipped} oversized file(s)]";
            }

            $this->comment($summary);
        }

        return self::SUCCESS;
    }
}
