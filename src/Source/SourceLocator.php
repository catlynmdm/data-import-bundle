<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Source;

use Catlyn\DataImportBundle\Exception\SourceException;
use Catlyn\DataImportBundle\Template\Template;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Where the files of the bundle live (var/catlyn-data-import): uploads per template, a copy per run (for "run again"),
 * downloads from URLs. Hands the run a local file whatever the source type.
 */
class SourceLocator
{
    public const ALLOWED_EXTENSIONS = ['xlsx', 'xls', 'xlsm', 'ods', 'csv', 'txt', 'tsv', 'json'];

    private readonly Filesystem $fs;

    /**
     * @param list<string>|null $sourceDirs folders files on the server may be read from; null: var/import of the project
     */
    public function __construct(
        private readonly string $storageDir,
        private readonly ?HttpClientInterface $http = null,
        private readonly string $projectDir = '',
        private readonly ?array $sourceDirs = null,
    ) {
        $this->fs = new Filesystem();
    }

    public function storageDir(): string
    {
        return rtrim($this->storageDir, '/');
    }

    /** Stores an upload for a template and returns its path. */
    public function storeUpload(Template $template, UploadedFile $file): string
    {
        $name = self::cleanName($file->getClientOriginalName());
        $extension = strtolower(pathinfo($name, \PATHINFO_EXTENSION));
        if (!\in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new SourceException(\sprintf('"%s" files can\'t be imported. Use xlsx, csv or json.', $extension ?: 'These'));
        }
        $dir = $this->storageDir().'/uploads/'.(int) $template->id;
        $this->fs->mkdir($dir);
        // only the latest upload of a template is kept
        foreach (glob($dir.'/*') ?: [] as $old) {
            $this->fs->remove($old);
        }
        $target = $dir.'/'.bin2hex(random_bytes(4)).'-'.$name;
        $file->move($dir, basename($target));

        return $target;
    }

    /**
     * The file a run of this template imports, copied into the run's folder.
     *
     * @return array{0: string, 1: string} path of the copy, file name shown in the log
     */
    public function fileForRun(Template $template, int $runId, ?string $file = null): array
    {
        $source = $template->source();
        $name = '';
        if ($file !== null && $file !== '') {
            $path = $file;
            $name = basename($file);
        } else {
            switch ($source['type']) {
                case 'path':
                    $path = $this->serverPath((string) $source['path']);
                    $name = basename($path);
                    break;
                case 'url':
                    [$path, $name] = $this->download((string) $source['url'], $runId);
                    break;
                default:
                    $path = (string) $source['uploadedFile'];
                    $name = (string) $source['uploadedName'] ?: basename($path);
                    if ($path === '') {
                        throw new SourceException('No file was uploaded for this template yet. Upload one on the Source tab.');
                    }
            }
        }
        if (!is_file($path)) {
            throw new SourceException(\sprintf('The file "%s" can\'t be found.', $name ?: $path));
        }
        $dir = $this->storageDir().'/runs/'.$runId;
        $this->fs->mkdir($dir);
        $target = $dir.'/'.self::cleanName($name ?: basename($path));
        if (realpath($path) !== realpath($target)) {
            $this->fs->copy($path, $target, true);
        }

        return [$target, preg_replace('/^[0-9a-f]{8}-/', '', $name) ?? $name];
    }

    public function serverPath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            throw new SourceException('Enter the path of the file on the server.');
        }
        $dirs = $this->allowedDirs();
        if ($dirs === []) {
            throw new SourceException('Files on the server are turned off here (setting catlyn_data_import.source_dirs).');
        }
        if (!str_starts_with($path, '/') && $this->projectDir !== '') {
            $path = rtrim($this->projectDir, '/').'/'.$path;
        }
        if (str_contains($path, '*')) {
            $matches = array_values(array_filter(glob($path) ?: [], fn (string $m) => $this->resolveInside($m, $dirs) !== null && is_file($m)));
            usort($matches, static fn ($a, $b) => filemtime($b) <=> filemtime($a));
            $path = $matches[0] ?? throw new SourceException(\sprintf('No file matches %s in %s.', $path, $this->describe($dirs)));
        }

        return $this->resolveInside($path, $dirs)
            ?? throw new SourceException(\sprintf('Files on the server are read only from %s.', $this->describe($dirs)));
    }

    /** @return list<string> the folders files on the server may be read from, relative to the project where possible */
    public function serverFolders(): array
    {
        $dirs = $this->allowedDirs();

        return $dirs === [] ? [] : explode(', ', $this->describe($dirs));
    }

    /** @return list<string> the existing allowed folders, resolved, with a trailing slash */
    private function allowedDirs(): array
    {
        $dirs = $this->sourceDirs ?? ($this->projectDir !== '' ? [rtrim($this->projectDir, '/').'/var/import'] : []);
        $out = [];
        foreach ($dirs as $dir) {
            $dir = trim((string) $dir);
            if ($dir !== '' && !str_starts_with($dir, '/') && $this->projectDir !== '') {
                $dir = rtrim($this->projectDir, '/').'/'.$dir;
            }
            if ($dir !== '' && ($real = realpath($dir)) !== false && is_dir($real)) {
                $out[] = rtrim($real, '/').'/';
            }
        }
        if ($out === [] && $dirs !== []) {
            // configured but not created yet: create the first one, so the message can point at it
            $first = (string) $dirs[0];
            if (!str_starts_with($first, '/') && $this->projectDir !== '') {
                $first = rtrim($this->projectDir, '/').'/'.$first;
            }
            try {
                $this->fs->mkdir($first);
            } catch (\Throwable) {
            }
            if (($real = realpath($first)) !== false) {
                $out[] = rtrim($real, '/').'/';
            }
        }

        return $out;
    }

    /**
     * The real path of $path (links and ".." resolved) if it lies in one of the folders, null otherwise. A missing
     * file in an allowed folder resolves too, so the run can say it is missing.
     *
     * @param list<string> $dirs
     */
    private function resolveInside(string $path, array $dirs): ?string
    {
        $real = realpath($path);
        if ($real === false) {
            if (\in_array(basename($path), ['', '.', '..'], true)) {
                return null;
            }
            $parent = realpath(\dirname($path));
            $real = $parent === false ? null : rtrim($parent, '/').'/'.basename($path);
        }
        if ($real === null) {
            return null;
        }
        foreach ($dirs as $dir) {
            if (str_starts_with($real, $dir)) {
                return $real;
            }
        }

        return null;
    }

    /** @param list<string> $dirs */
    private function describe(array $dirs): string
    {
        $root = $this->projectDir !== '' ? (realpath($this->projectDir) ?: $this->projectDir) : '';
        $names = array_map(static fn (string $d) => $root !== '' && str_starts_with($d, rtrim($root, '/').'/') ? substr($d, \strlen(rtrim($root, '/')) + 1) : $d, $dirs);

        return implode(', ', array_map(static fn (string $d) => rtrim($d, '/'), $names));
    }

    /** @return array{0: string, 1: string} */
    private function download(string $url, int $runId): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new SourceException('The URL must start with http:// or https://.');
        }
        if ($this->http === null) {
            throw new SourceException('Downloads need symfony/http-client.');
        }
        try {
            $response = $this->http->request('GET', $url, ['timeout' => 120]);
            $content = $response->getContent();
        } catch (\Throwable $e) {
            throw new SourceException('The file could not be downloaded: '.$e->getMessage());
        }
        $name = self::cleanName(basename((string) parse_url($url, \PHP_URL_PATH)) ?: 'download');
        if (!str_contains($name, '.')) {
            $type = (string) ($response->getHeaders(false)['content-type'][0] ?? '');
            $name .= str_contains($type, 'json') ? '.json' : (str_contains($type, 'csv') || str_contains($type, 'text') ? '.csv' : '.xlsx');
        }
        $dir = $this->storageDir().'/runs/'.$runId;
        $this->fs->mkdir($dir);
        $this->fs->dumpFile($dir.'/'.$name, $content);

        return [$dir.'/'.$name, $name];
    }

    public function removeRunFiles(int $runId): void
    {
        $this->fs->remove($this->storageDir().'/runs/'.$runId);
    }

    public static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^\w.\- ]+/u', '_', $name) ?? 'file';

        return trim($name, '. ') ?: 'file';
    }
}
