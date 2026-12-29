<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Tests\Unit\Source;

use Catlyn\DataImportBundle\Exception\SourceException;
use Catlyn\DataImportBundle\Source\SourceLocator;
use Catlyn\DataImportBundle\Template\Template;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SourceLocatorTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = realpath(sys_get_temp_dir()).'/di-locator-'.uniqid();
        mkdir($this->project.'/var/import/supplier', 0o777, true);
        file_put_contents($this->project.'/.env', "APP_SECRET=secret\n");
        file_put_contents($this->project.'/var/import/supplier/a.csv', "SKU\nA-1\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    private function locator(?array $dirs = null): SourceLocator
    {
        return new SourceLocator($this->project.'/var/catlyn-data-import', null, $this->project, $dirs);
    }

    public function testReadsFilesInTheImportFolder(): void
    {
        self::assertSame($this->project.'/var/import/supplier/a.csv', $this->locator()->serverPath('var/import/supplier/a.csv'));
        self::assertSame($this->project.'/var/import/supplier/a.csv', $this->locator()->serverPath($this->project.'/var/import/supplier/a.csv'));
        self::assertSame($this->project.'/var/import/supplier/a.csv', $this->locator()->serverPath('var/import/supplier/*.csv'));
    }

    public function testAMissingFileInTheFolderIsLeftToTheRun(): void
    {
        self::assertSame($this->project.'/var/import/later.csv', $this->locator()->serverPath('var/import/later.csv'));
    }

    /** @return iterable<string, array{string}> */
    public static function outside(): iterable
    {
        yield 'project file' => ['.env'];
        yield 'absolute path' => ['/etc/passwd'];
        yield 'parent folder' => ['var/import/../../.env'];
        yield 'folder itself' => ['var/import/..'];
        yield 'missing folder outside' => ['/nowhere/a.csv'];
        yield 'wildcard outside' => ['*'];
    }

    /** @dataProvider outside */
    #[\PHPUnit\Framework\Attributes\DataProvider('outside')]
    public function testRefusesFilesOutsideTheFolder(string $path): void
    {
        $this->expectException(SourceException::class);
        $this->locator()->serverPath($path);
    }

    public function testRefusesALinkThatLeavesTheFolder(): void
    {
        symlink($this->project.'/.env', $this->project.'/var/import/env.csv');
        $this->expectException(SourceException::class);
        $this->expectExceptionMessage('read only from var/import');
        $this->locator()->serverPath('var/import/env.csv');
    }

    public function testAnEmptyListTurnsServerFilesOff(): void
    {
        $this->expectException(SourceException::class);
        $this->expectExceptionMessage('turned off');
        $this->locator([])->serverPath('var/import/supplier/a.csv');
    }

    public function testOtherConfiguredFolders(): void
    {
        mkdir($this->project.'/exchange');
        file_put_contents($this->project.'/exchange/b.csv', "SKU\n");
        $locator = $this->locator(['exchange']);
        self::assertSame($this->project.'/exchange/b.csv', $locator->serverPath('exchange/b.csv'));
        $this->expectException(SourceException::class);
        $locator->serverPath('var/import/supplier/a.csv');
    }

    public function testRefusesUrlsOfPrivateNetworks(): void
    {
        $http = new NoPrivateNetworkHttpClient(new MockHttpClient(new MockResponse("SKU\nA-1\n")));
        $locator = new SourceLocator($this->project.'/var/catlyn-data-import', $http, $this->project);
        foreach (['http://127.0.0.1/a.csv', 'http://169.254.169.254/latest/meta-data/', 'http://10.0.0.5/a.csv', 'http://[::1]/a.csv'] as $url) {
            try {
                $locator->fileForRun(new Template(null, 'test', 'Product', ['source' => ['type' => 'url', 'url' => $url]]), 1);
                self::fail($url.' was downloaded');
            } catch (SourceException $e) {
                self::assertStringContainsString('could not be downloaded', $e->getMessage(), $url);
            }
        }
    }
}
