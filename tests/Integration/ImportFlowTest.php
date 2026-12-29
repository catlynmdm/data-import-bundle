<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Tests\Integration;

use Catlyn\DataImportBundle\Message\DownloadAssets;
use Catlyn\DataImportBundle\Message\PrepareRun;
use Catlyn\DataImportBundle\Message\ProcessBatch;
use Catlyn\DataImportBundle\MessageHandler\DownloadAssetsHandler;
use Catlyn\DataImportBundle\MessageHandler\RunHandlers;
use Catlyn\DataImportBundle\Run\ImportRunner;
use Catlyn\DataImportBundle\Sheet\SheetBuilder;
use Catlyn\DataImportBundle\Run\Run;
use Catlyn\DataImportBundle\Run\RunRepository;
use Catlyn\DataImportBundle\Template\Template;
use Catlyn\DataImportBundle\Template\TemplateRepository;
use Catlyn\DataImportBundle\Tests\Integration\Support\Sheets;
use Catlyn\DataImportBundle\Tests\Integration\Support\TestCatalog;
use Catlyn\Model\Asset;
use Catlyn\Model\DataObject;
use Catlyn\Model\DataObject\Concrete;
use Catlyn\Model\DataObject\Data\QuantityValue;
use Catlyn\Test\KernelTestCase;
use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The acceptance scenario: a supplier sheet is imported with a template – create, update, refuse with a reason,
 * empty cells keep values, Classification Store values with a unit, photos downloaded in the background,
 * and importing the same file again creates no duplicates.
 *
 * Needs a Catlyn project with the bundle installed (CATLYN_PROJECT_ROOT, KERNEL_CLASS), see CONTRIBUTING.md.
 */
final class ImportFlowTest extends KernelTestCase
{
    private const FOLDER = '/DataImportTest';
    private const HEADERS = ['SKU *', 'Name *', 'Price *', 'Stock', 'Active', 'Color', 'Brand', 'Categories', 'Max weight', 'Foldable', 'Material', 'Colours', 'Images', 'Released'];

    /** @var resource|null */
    private static $server;
    private static string $base = '';
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        if (!getenv('CATLYN_PROJECT_ROOT')) {
            self::markTestSkipped('Integration tests run inside a Catlyn project (set CATLYN_PROJECT_ROOT).');
        }
        self::$dir = sys_get_temp_dir().'/catlyn-di-test-'.getmypid();
        @mkdir(self::$dir.'/web', 0o777, true);
        $png = imagecreatetruecolor(4, 4);
        imagefill($png, 0, 0, imagecolorallocate($png, 200, 30, 30));
        imagepng($png, self::$dir.'/web/red.png');
        $port = random_int(20000, 40000);
        self::$server = proc_open(['php', '-S', '127.0.0.1:'.$port, '-t', self::$dir.'/web'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        self::$base = 'http://127.0.0.1:'.$port;
        usleep(300000);
    }

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$server)) {
            proc_terminate(self::$server);
        }
    }

    protected function setUp(): void
    {
        self::bootKernel();
        self::assertTrue(
            static::getContainer()->getParameter('catlyn_data_import.allow_private_urls'),
            'The tests download photos from a local web server: set catlyn_data_import.allow_private_urls to true in the test project (CONTRIBUTING.md).',
        );
        TestCatalog::ensure();
        TestCatalog::clean(self::FOLDER);
        $this->db()->executeStatement("DELETE FROM catlyn_data_import_template WHERE name LIKE 'DI test%'");
        foreach (['DI-ACME', 'DI-Ortho'] as $name) {
            $this->object('DiBrand', self::FOLDER.'/Brands', $name, ['name' => $name]);
        }
        foreach (['Walkers', 'Rollators'] as $name) {
            $this->object('DiCategory', self::FOLDER.'/Categories', $name, ['name' => $name]);
        }
        $this->drainTransport();
    }

    protected function tearDown(): void
    {
        TestCatalog::clean(self::FOLDER);
        $assets = Asset::getByPath(self::FOLDER);
        $assets?->delete();
        $this->db()->executeStatement("DELETE FROM catlyn_data_import_template WHERE name LIKE 'DI test%'");
        parent::tearDown();
    }

    public function testCreateUpdateRefuseKeepAndNoDuplicates(): void
    {
        $template = $this->template();
        $image = self::$base.'/red.png';

        // 1. new products: one good, five with a wrong value
        $file = Sheets::xlsx(self::$dir.'/first.xlsx', self::HEADERS, [
            ['A-1', 'Walker Light', '99.50', '5', 'Yes', 'Red', 'DI-ACME', 'Walkers | Rollators', '120', 'Yes', 'Aluminium', 'Black|Grey', $image, '2026-03-01'],
            ['A-2', 'Walker Two', 'abc', '1', 'Yes', 'Red', 'DI-ACME', 'Walkers', '', '', '', '', '', ''],
            ['A-3', 'Walker Three', '10', '1', 'No', 'Blue', 'DI-ACME', 'Walkers', '', '', 'Wood', '', '', ''],
            ['A-4', 'Walker Four', '10', '1', 'No', 'Blue', 'Nope', 'Walkers', '', '', '', '', '', ''],
            ['A-5', '', '10', '1', 'No', 'Blue', 'DI-ACME', 'Walkers', '', '', '', '', '', ''],
            ['A-6', 'Walker Six', '10', '1.5', 'maybe', 'Green', 'DI-ACME', 'Shoes', '-3', '', '', 'Pink', 'not-a-url', '31.02.2026'],
        ]);
        $run = $this->runner()->start($template, $file, sync: true);
        self::assertSame(Run::FINISHED, $run->status, (string) $run->message);
        self::assertSame([6, 1, 0, 0, 5], [$run->total, $run->created, $run->updated, $run->unchanged, $run->refused]);

        $messages = $this->refusals($run);
        self::assertSame('SKU A-2 not imported: Price "abc" is not a number of 0 or more', $messages['A-2']);
        self::assertStringContainsString('Material "Wood" is not allowed (allowed: Aluminium, Steel)', $messages['A-3']);
        self::assertStringContainsString('Brand "Nope" not found', $messages['A-4']);
        self::assertStringContainsString('Name is required for a new object', $messages['A-5']);
        // every problem of a row at once
        foreach (['Stock "1.5" is not a whole number', 'Active "maybe" is not Yes or No', 'Color "Green" is not allowed', 'Categories "Shoes" not found', 'Max weight "-3" is not a number of 0 or more', 'Colours "Pink" is not allowed', 'Images "not-a-url" is not a web address', 'Released "31.02.2026" is not a date'] as $problem) {
            self::assertStringContainsString($problem, $messages['A-6']);
        }

        $product = $this->product('A-1');
        self::assertSame('Walker Light', $product->get('name', 'en'));
        self::assertEquals(99.5, $product->get('price'));
        self::assertSame(5, (int) $product->get('stock'));
        self::assertTrue($product->get('active'));
        self::assertSame('red', $product->get('color'));
        self::assertSame('DI-ACME', $product->get('brand')->get('name'));
        self::assertSame(['Walkers', 'Rollators'], array_map(static fn ($c) => $c->get('name'), $product->get('categories')));
        self::assertSame('2026-03-01', $product->get('released')->format('Y-m-d'));
        self::assertTrue($product->isPublished());
        self::assertSame(self::FOLDER.'/Products/A-1', $product->getRealFullPath());
        $weight = $this->attribute($product, 'maxWeight');
        self::assertInstanceOf(QuantityValue::class, $weight);
        self::assertEquals(120, $weight->getValue());
        self::assertSame('kg', $weight->getUnit()?->getAbbreviation());
        self::assertTrue($this->attribute($product, 'foldable'));
        self::assertSame('Aluminium', $this->attribute($product, 'material'));
        self::assertSame(['Black', 'Grey'], $this->attribute($product, 'colours'));

        // photos: not downloaded during the import, but by the background job
        self::assertSame([], array_filter($product->get('gallery')?->getItems() ?? []));
        self::assertSame(1, $this->processAssetJobs());
        $product = $this->product('A-1');
        self::assertCount(1, $product->get('gallery')->getItems());
        $assetId = (int) $product->get('gallery')->getItems()[0]->getImage()->getId();

        // 2. update: new price, empty cells keep the values; a second product with the same photo
        $file = Sheets::xlsx(self::$dir.'/second.xlsx', self::HEADERS, [
            ['A-1', '', '12', '', '', '', '', '', '', '', '', '', '', ''],
            ['A-7', 'Rollator', '150', '2', 'No', 'Blue', 'DI-Ortho', 'Rollators', '0.13', 'No', 'Steel', 'Blue', $image, ''],
        ]);
        $run = $this->runner()->start($template, $file, sync: true);
        self::assertSame([1, 1, 0, 0], [$run->created, $run->updated, $run->unchanged, $run->refused], json_encode($this->refusals($run)));
        $product = $this->product('A-1');
        self::assertEquals(12, $product->get('price'));
        self::assertSame('Walker Light', $product->get('name', 'en'));
        self::assertSame(5, (int) $product->get('stock'));
        self::assertEquals(120, $this->attribute($product, 'maxWeight')->getValue());
        self::assertSame('Aluminium', $this->attribute($product, 'material'));
        self::assertCount(1, $product->get('gallery')->getItems(), 'an empty image cell keeps the photos');
        self::assertSame(1, $this->processAssetJobs());
        self::assertSame($assetId, (int) $this->product('A-7')->get('gallery')->getItems()[0]->getImage()->getId(), 'the photo of the same URL is reused');

        // 3. the same file again: nothing changes, no duplicates
        $run = $this->runner()->start($template, $file, sync: true);
        self::assertSame([0, 0, 2, 0], [$run->created, $run->updated, $run->unchanged, $run->refused]);
        self::assertSame(1, $this->countSku('A-1'));
        self::assertSame(1, $this->countSku('A-7'));
    }

    public function testExcelSheetForTheTemplate(): void
    {
        $content = static::getContainer()->get(SheetBuilder::class)->build($this->template());
        $file = self::$dir.'/sheet.xlsx';
        file_put_contents($file, $content);
        $book = IOFactory::load($file);
        self::assertSame(['Products', 'Instructions', 'Lists'], $book->getSheetNames());
        $data = $book->getSheet(0);
        $headers = $data->rangeToArray('A1:N1')[0];
        self::assertSame(['SKU *', 'Name *', 'Price *', 'Stock', 'Active', 'Color', 'Brand', 'Categories', 'Max weight', 'Foldable', 'Material', 'Colours', 'Images', 'Released'], $headers);

        $lists = [];
        foreach ($book->getSheetByName('Lists')->toArray() as $i => $row) {
            foreach ($row as $c => $value) {
                if ($i === 0) {
                    $lists[$c] = ['name' => $value, 'values' => []];
                } elseif ($value !== null) {
                    $lists[$c]['values'][] = $value;
                }
            }
        }
        $byName = array_column($lists, 'values', 'name');
        self::assertSame(['Yes', 'No'], $byName['Active']);
        self::assertSame(['Red', 'Blue'], $byName['Color'], 'option labels, which the import accepts too');
        self::assertSame([], array_diff(['DI-ACME', 'DI-Ortho'], $byName['Brand']));
        self::assertSame(['Rollators', 'Walkers'], $byName['Categories']);
        self::assertSame(['Aluminium', 'Steel'], $byName['Material']);
        self::assertSame(['Black', 'Grey', 'Blue'], $byName['Colours']);

        $validations = $data->getDataValidationCollection();
        self::assertSame('decimal', $validations['C2:C5001']->getType(), 'price: numbers only');
        self::assertSame('0', $validations['C2:C5001']->getFormula1());
        self::assertSame('whole', $validations['D2:D5001']->getType(), 'stock: whole numbers');
        self::assertSame('stop', $validations['F2:F5001']->getErrorStyle(), 'a select only takes its options');
        self::assertSame('warning', $validations['H2:H5001']->getErrorStyle(), 'several categories can be written in one cell');
        self::assertStringContainsString('Several values', $data->getComment('L1')->getText()->getPlainText());
        self::assertStringContainsString('Max. user weight', $book->getSheetByName('Instructions')->getCell('C18')->getValue().' '.$data->getComment('I1')->getText()->getPlainText());
    }

    public function testDryRunSavesNothing(): void
    {
        $template = $this->template();
        $file = Sheets::xlsx(self::$dir.'/dry.xlsx', self::HEADERS, [
            ['D-1', 'Dry one', '10', '1', 'Yes', 'Red', 'DI-ACME', 'Walkers', '80', 'Yes', 'Steel', '', '', ''],
            ['D-2', 'Dry two', 'x', '1', 'Yes', 'Red', 'DI-ACME', 'Walkers', '', '', '', '', '', ''],
        ]);
        $run = $this->runner()->start($template, $file, dryRun: true, sync: true);
        self::assertTrue($run->dryRun);
        self::assertSame([1, 1], [$run->created, $run->refused]);
        self::assertSame(0, $this->countSku('D-1'));
        self::assertNull(DataObject::getByPath(self::FOLDER.'/Products'), 'a dry run creates no folders');
        $rows = $this->runs()->rows($run->id);
        self::assertSame('created', $rows[0]['outcome']);
        self::assertStringContainsString('Dry one', (string) $rows[0]['message']);
    }

    public function testRunsThroughMessengerInBatches(): void
    {
        $template = $this->template(['batchSize' => 2]);
        $rows = [];
        for ($i = 1; $i <= 5; ++$i) {
            $rows[] = ['M-'.$i, 'Queued '.$i, (string) (10 * $i), '1', 'Yes', 'Red', 'DI-ACME', 'Walkers', '', '', '', '', '', ''];
        }
        $file = Sheets::xlsx(self::$dir.'/queued.xlsx', self::HEADERS, $rows);
        $run = $this->runner()->start($template, $file);
        self::assertSame(Run::PREPARING, $run->status);

        $handled = $this->drainTransport();
        self::assertSame(1 + 3, $handled, 'prepare + three batches of two');
        $run = $this->runs()->get($run->id);
        self::assertSame(Run::FINISHED, $run->status);
        self::assertSame([5, 5], [$run->processed, $run->created]);
        self::assertSame(1, $this->countSku('M-5'));
    }

    public function testCancel(): void
    {
        $template = $this->template(['batchSize' => 1]);
        $file = Sheets::xlsx(self::$dir.'/cancel.xlsx', self::HEADERS, [
            ['C-1', 'One', '1', '', '', '', '', '', '', '', '', '', '', ''],
            ['C-2', 'Two', '1', '', '', '', '', '', '', '', '', '', '', ''],
        ]);
        $run = $this->runner()->start($template, $file);
        $this->runner()->prepare($run->id);
        $this->runner()->processBatch($run->id, false);
        $this->runner()->cancel($this->runs()->get($run->id));
        $this->drainTransport();
        $run = $this->runs()->get($run->id);
        self::assertSame(Run::CANCELLED, $run->status);
        self::assertSame(1, $run->created);
        self::assertSame(0, $this->countSku('C-2'));
    }

    // ---------------------------------------------------------------------------------------------------------------

    public function testMigratedDataImporterConfigurationImports(): void
    {
        $store = DataObject\Classificationstore\StoreConfig::getByName(TestCatalog::STORE);
        $group = DataObject\Classificationstore\GroupConfig::getByName(TestCatalog::GROUP, $store->getId());
        $key = DataObject\Classificationstore\KeyConfig::getByName('maxWeight', $store->getId());
        $direct = static fn (string $field, string $language = '') => ['type' => 'direct', 'settings' => ['fieldName' => $field, 'language' => $language, 'writeIfSourceIsEmpty' => false, 'writeIfTargetIsNotEmpty' => true]];
        $pimcore = [
            'general' => ['active' => true, 'type' => 'dataImporterDataObject', 'name' => 'DI test migrated '.uniqid(), 'group' => 'DI tests'],
            'loaderConfig' => ['type' => 'upload', 'settings' => []],
            'interpreterConfig' => ['type' => 'xlsx', 'settings' => ['skipFirstRow' => true, 'sheetName' => 'Products']],
            'resolverConfig' => [
                'elementType' => 'dataObject',
                'dataObjectClassId' => DataObject\ClassDefinition::getByName('DiProduct')->getId(),
                'loadingStrategy' => ['type' => 'attribute', 'settings' => ['dataSourceIndex' => '0', 'attributeName' => 'sku', 'language' => '']],
                'createLocationStrategy' => ['type' => 'staticPath', 'settings' => ['path' => self::FOLDER.'/Migrated']],
                'publishingStrategy' => ['type' => 'alwaysPublish', 'settings' => []],
            ],
            'mappingConfig' => [
                ['label' => 'SKU', 'dataSourceIndex' => ['0'], 'dataTarget' => $direct('sku'), 'transformationPipeline' => [['type' => 'trim', 'settings' => ['mode' => 'both']]]],
                ['label' => 'Name', 'dataSourceIndex' => ['1'], 'dataTarget' => $direct('name', 'en'), 'transformationPipeline' => [['type' => 'trim', 'settings' => ['mode' => 'both']]]],
                ['label' => 'Price', 'dataSourceIndex' => ['2'], 'dataTarget' => $direct('price'), 'transformationPipeline' => [['type' => 'numeric', 'settings' => []]]],
                ['label' => 'Brand', 'dataSourceIndex' => ['3'], 'dataTarget' => $direct('brand'), 'transformationPipeline' => [['type' => 'loadDataObject', 'settings' => ['loadStrategy' => 'attribute', 'attributeDataObjectClassId' => DataObject\ClassDefinition::getByName('DiBrand')->getId(), 'attributeName' => 'name']]]],
                ['label' => 'Max weight', 'dataSourceIndex' => ['4'], 'dataTarget' => ['type' => 'classificationstore', 'settings' => ['fieldName' => 'attributes', 'keyId' => $group->getId().'-'.$key->getId(), 'language' => '']], 'transformationPipeline' => [['type' => 'quantityValue', 'settings' => ['unitSourceSelect' => 'static', 'staticUnitSelect' => 'di-kg']]]],
            ],
            'executionConfig' => ['cronDefinition' => ''],
        ];
        $conversion = static::getContainer()->get(\Catlyn\DataImportBundle\Migration\DataImporterConverter::class)->convert($pimcore);
        self::assertSame('DiProduct', $conversion->className);
        $template = $this->templates()->save(new Template(null, $conversion->name, $conversion->className, $conversion->config, $conversion->group));
        self::assertSame([], static::getContainer()->get(\Catlyn\DataImportBundle\Template\TemplateValidator::class)->problems($template));

        // the Excel sheet has the mapping labels at the columns' positions
        $sheet = self::$dir.'/migrated-sheet.xlsx';
        file_put_contents($sheet, static::getContainer()->get(SheetBuilder::class)->build($template));
        self::assertSame(['SKU *', 'Name', 'Price', 'Brand', 'Max weight'], IOFactory::load($sheet)->getSheet(0)->rangeToArray('A1:E1')[0]);

        $file = Sheets::xlsx(self::$dir.'/migrated.xlsx', ['SKU *', 'Name', 'Price', 'Brand', 'Max weight'], [
            ['M-1', 'Migrated walker', '75', 'DI-Ortho', '110'],
            ['M-2', 'Migrated chair', '-5', 'Nobody', '12'],
        ]);
        $run = $this->runner()->start($template, $file, sync: true);
        self::assertSame([2, 1, 1], [$run->total, $run->created, $run->refused], (string) $run->message);
        $product = $this->product('M-1');
        self::assertSame(self::FOLDER.'/Migrated/', $product->getPath());
        self::assertSame('DI-Ortho', $product->get('brand')->get('name'));
        self::assertEqualsWithDelta(110.0, $this->attribute($product, 'maxWeight')->getValue(), 0.001);
        self::assertStringContainsString('Brand "Nobody"', $this->refusals($run)['M-2'], 'negative prices pass, as in Pimcore; the unknown brand refuses the row');
    }

    public function testSheetOfATemplateWithoutHeaderRowImports(): void
    {
        $direct = static fn (string $field, array $more = []) => ['type' => 'direct', 'settings' => ['field' => $field] + $more];
        $template = $this->templates()->save(new Template(null, 'DI test no header '.uniqid(), 'DiProduct', [
            'source' => ['type' => 'upload', 'format' => 'xlsx', 'sheet' => 'Products', 'headerRow' => 0],
            'resolver' => ['match' => ['type' => 'field', 'settings' => ['column' => 0, 'field' => 'sku', 'label' => 'SKU']], 'folder' => ['type' => 'static', 'path' => self::FOLDER.'/NoHeader']],
            'mappings' => [
                ['label' => 'Name', 'columns' => [1], 'target' => $direct('name', ['language' => 'en']), 'required' => 'new'],
                ['label' => 'Price', 'columns' => [2], 'operators' => [['type' => 'numeric']], 'target' => $direct('price')],
            ],
        ]));
        self::assertSame([], static::getContainer()->get(\Catlyn\DataImportBundle\Template\TemplateValidator::class)->problems($template));

        $file = self::$dir.'/no-header.xlsx';
        file_put_contents($file, static::getContainer()->get(SheetBuilder::class)->build($template));
        $book = IOFactory::load($file);
        $data = $book->getSheet(0);
        self::assertNull($data->getCell('A1')->getValue(), 'no header row: data starts in row 1');
        self::assertStringStartsWith('SKU *', $data->getComment('A1')->getText()->getPlainText(), 'the column name is a note on the first cell');
        self::assertSame('decimal', $data->getDataValidationCollection()['C1:C5000']->getType());
        self::assertSame('B: Name', $book->getSheetByName('Instructions')->getCell('A11')->getValue());

        // filled in and imported with the same template: every row is data
        $data->fromArray([['N-1', 'No header walker', '20'], ['N-2', 'No header chair', '30']], null, 'A1');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($file);
        $run = $this->runner()->start($template, $file, sync: true);
        self::assertSame([2, 2, 0], [$run->total, $run->created, $run->refused], (string) $run->message);
        self::assertSame('No header chair', $this->product('N-2')->get('name', 'en'));
    }

    public function testLocalizedFieldGetsTheLanguageOfItsColumn(): void
    {
        $languages = \Catlyn\Tool::getValidLanguages();
        $other = array_values(array_diff($languages, ['en']))[0] ?? null;
        if (!\in_array('en', $languages, true) || $other === null) {
            self::markTestSkipped('Needs English and one more system language.');
        }
        $direct = static fn (string $field, array $more = []) => ['type' => 'direct', 'settings' => ['field' => $field] + $more];
        $template = $this->templates()->save(new Template(null, 'DI test languages '.uniqid(), 'DiProduct', [
            'source' => ['type' => 'upload', 'format' => 'xlsx', 'sheet' => 'Products', 'headerRow' => 1],
            'resolver' => ['match' => ['type' => 'field', 'settings' => ['column' => 'SKU', 'field' => 'sku']], 'folder' => ['type' => 'static', 'path' => self::FOLDER.'/Languages']],
            'mappings' => [
                ['label' => 'Name (en)', 'columns' => ['Name (en)'], 'target' => $direct('name', ['language' => 'en']), 'required' => 'new'],
                ['label' => 'Name (other)', 'columns' => ['Name (other)'], 'target' => $direct('name', ['language' => $other])],
            ],
        ]));

        $file = Sheets::xlsx(self::$dir.'/languages.xlsx', ['SKU', 'Name (en)', 'Name (other)'], [['L-1', 'Walker', 'Gehhilfe']]);
        $run = $this->runner()->start($template, $file, sync: true);
        self::assertSame([1, 0], [$run->created, $run->refused], json_encode($this->refusals($run)));
        $product = $this->product('L-1');
        self::assertSame('Walker', $product->get('name', 'en'), 'the column of the other language must not overwrite English');
        self::assertSame('Gehhilfe', $product->get('name', $other));
    }

    public function testValidatorSaysWhatIsMissing(): void
    {
        $problems = static::getContainer()->get(\Catlyn\DataImportBundle\Template\TemplateValidator::class)->problems(new Template(null, 'DI test x', '', []));
        self::assertContains('Choose the class of the objects.', $problems);
        $problems = static::getContainer()->get(\Catlyn\DataImportBundle\Template\TemplateValidator::class)->problems(new Template(null, 'DI test x', 'Gone', []));
        self::assertContains('Choose the class of the objects (class "Gone" not found).', $problems);
    }

    private function template(array $processing = []): Template
    {
        $direct = static fn (string $field, array $more = []) => ['type' => 'direct', 'settings' => ['field' => $field] + $more];
        $cs = static fn (string $key) => ['type' => 'classificationStore', 'settings' => ['field' => 'attributes', 'group' => TestCatalog::GROUP, 'key' => $key]];
        $template = new Template(null, 'DI test '.uniqid(), 'DiProduct', [
            'source' => ['type' => 'upload', 'format' => 'xlsx', 'sheet' => 'Products', 'headerRow' => 1],
            'resolver' => [
                'match' => ['type' => 'field', 'settings' => ['column' => 'SKU', 'field' => 'sku', 'label' => 'SKU']],
                'folder' => ['type' => 'static', 'path' => self::FOLDER.'/Products'],
                'publish' => 'always',
            ],
            'mappings' => [
                ['label' => 'Name', 'columns' => ['Name'], 'operators' => [['type' => 'trim']], 'target' => $direct('name', ['language' => 'en']), 'required' => 'new'],
                ['label' => 'Price', 'columns' => ['Price'], 'operators' => [['type' => 'numeric', 'settings' => ['min' => 0]]], 'target' => $direct('price'), 'required' => 'new'],
                ['label' => 'Stock', 'columns' => ['Stock'], 'operators' => [['type' => 'numeric', 'settings' => ['integer' => true]]], 'target' => $direct('stock')],
                ['label' => 'Active', 'columns' => ['Active'], 'operators' => [['type' => 'boolean']], 'target' => $direct('active')],
                ['label' => 'Color', 'columns' => ['Color'], 'target' => $direct('color')],
                ['label' => 'Brand', 'columns' => ['Brand'], 'target' => ['type' => 'relation', 'settings' => ['field' => 'brand', 'by' => 'field', 'class' => 'DiBrand', 'lookupField' => 'name']]],
                ['label' => 'Categories', 'columns' => ['Categories'], 'operators' => [['type' => 'explode', 'settings' => ['separator' => '|']], ['type' => 'lookup', 'settings' => ['class' => 'DiCategory', 'field' => 'name']]], 'target' => $direct('categories')],
                ['label' => 'Max weight', 'columns' => ['Max weight'], 'operators' => [['type' => 'quantityValue', 'settings' => ['unitSource' => 'static', 'unit' => 'kg', 'min' => 0]]], 'target' => $cs('maxWeight')],
                ['label' => 'Foldable', 'columns' => ['Foldable'], 'operators' => [['type' => 'boolean']], 'target' => $cs('foldable')],
                ['label' => 'Material', 'columns' => ['Material'], 'target' => $cs('material')],
                ['label' => 'Colours', 'columns' => ['Colours'], 'operators' => [['type' => 'explode']], 'target' => $cs('colours')],
                ['label' => 'Images', 'columns' => ['Images'], 'target' => ['type' => 'assetUrl', 'settings' => ['field' => 'gallery', 'folder' => self::FOLDER.'/Photos']]],
                ['label' => 'Released', 'columns' => ['Released'], 'operators' => [['type' => 'date', 'settings' => ['formats' => 'Y-m-d']]], 'target' => $direct('released')],
            ],
            'processing' => $processing + ['batchSize' => 200, 'mode' => 'sequential'],
        ]);

        return $this->templates()->save($template);
    }

    /** @return array<string, string> identifier => message */
    private function refusals(Run $run): array
    {
        $out = [];
        foreach ($this->runs()->rows($run->id, ['refused']) as $row) {
            $out[$row['identifier']] = (string) $row['message'];
        }

        return $out;
    }

    private function product(string $sku): Concrete
    {
        $list = new DataObject\DiProduct\Listing();
        $list->setUnpublished(true);
        $list->setCondition('sku = ?', [$sku]);
        $ids = $list->loadIdList();
        self::assertCount(1, $ids, 'product '.$sku);

        return DataObject\Concrete::getById((int) $ids[0], ['force' => true]);
    }

    private function countSku(string $sku): int
    {
        return (int) $this->db()->fetchOne('SELECT COUNT(*) FROM object_diproduct WHERE sku = ?', [$sku]);
    }

    private function attribute(Concrete $product, string $key): mixed
    {
        $config = DataObject\Classificationstore\KeyConfig::getByName($key, (int) DataObject\Classificationstore\StoreConfig::getByName(TestCatalog::STORE)->getId());
        $group = DataObject\Classificationstore\GroupConfig::getByName(TestCatalog::GROUP, (int) $config->getStoreId());

        return $product->get('attributes')->getLocalizedKeyValue((int) $group->getId(), (int) $config->getId());
    }

    private function object(string $class, string $folder, string $key, array $values): void
    {
        $className = '\\Catlyn\\Model\\DataObject\\'.$class;
        $object = new $className();
        $object->setParent(DataObject\Service::createFolderByPath($folder));
        $object->setKey($key);
        $object->setPublished(true);
        foreach ($values as $field => $value) {
            $object->set($field, $value);
        }
        $object->save();
    }

    /** Handles the asset jobs waiting in the transport. @return int how many */
    private function processAssetJobs(): int
    {
        $count = 0;
        foreach ($this->transport()->get() as $envelope) {
            $this->transport()->ack($envelope);
            if ($envelope->getMessage() instanceof DownloadAssets) {
                static::getContainer()->get(DownloadAssetsHandler::class)($envelope->getMessage());
                ++$count;
            }
        }

        return $count + ($count > 0 ? $this->processAssetJobs() : 0);
    }

    /** Handles every message of the transport, as a worker would. @return int run messages handled */
    private function drainTransport(): int
    {
        $handled = 0;
        for ($guard = 0; $guard < 100; ++$guard) {
            $envelopes = iterator_to_array($this->transport()->get());
            if ($envelopes === []) {
                break;
            }
            foreach ($envelopes as $envelope) {
                $this->transport()->ack($envelope);
                $message = $envelope->getMessage();
                $handlers = static::getContainer()->get(RunHandlers::class);
                if ($message instanceof PrepareRun) {
                    $handlers->prepare($message);
                    ++$handled;
                } elseif ($message instanceof ProcessBatch) {
                    $handlers->batch($message);
                    ++$handled;
                }
            }
        }

        return $handled;
    }

    private function transport(): TransportInterface
    {
        return static::getContainer()->get('messenger.transport.catlyn_data_import');
    }

    private function runner(): ImportRunner
    {
        return static::getContainer()->get(ImportRunner::class);
    }

    private function runs(): RunRepository
    {
        return static::getContainer()->get(RunRepository::class);
    }

    private function templates(): TemplateRepository
    {
        return static::getContainer()->get(TemplateRepository::class);
    }

    private function db(): Connection
    {
        return static::getContainer()->get('doctrine.dbal.default_connection');
    }
}
