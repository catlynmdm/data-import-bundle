<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Sheet;

use Catlyn\DataImportBundle\Mapping\ColumnHint;
use Catlyn\DataImportBundle\Mapping\OperatorRegistry;
use Catlyn\DataImportBundle\Mapping\SheetHintInterface;
use Catlyn\DataImportBundle\Mapping\TargetRegistry;
use Catlyn\DataImportBundle\Resolver\MatchStrategyRegistry;
use Catlyn\DataImportBundle\Resolver\Resolver;
use Catlyn\DataImportBundle\Template\Template;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Comment;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The Excel sheet for a template: one column per mapped column (required ones marked *), dropdowns from the targets
 * (select options, related objects, Yes/No), number validation, a note per column and an Instructions tab.
 * Filled in and uploaded, it imports with the template as it is.
 */
class SheetBuilder
{
    public const ROWS = 5000;

    /** @param iterable<ListProviderInterface> $providers */
    public function __construct(
        private readonly TargetRegistry $targets,
        private readonly OperatorRegistry $operators,
        private readonly MatchStrategyRegistry $strategies,
        #[AutowireIterator('catlyn_data_import.sheet_list')] private readonly iterable $providers = [],
    ) {
    }

    /**
     * @return list<array{header: string, required: bool, hint: ColumnHint, label: string}>
     */
    public function columns(Template $template): array
    {
        $class = Resolver::classDefinition($template->className);
        $columns = [];
        $positions = []; // columns referenced by position (0 = first), e.g. in templates migrated from Pimcore
        $add = static function (int|string $ref, bool $required, ColumnHint $hint, string $label) use (&$columns, &$positions): void {
            if (\is_int($ref)) {
                if ($ref < 0) {
                    return;
                }
                if (isset($positions[$ref])) {
                    $positions[$ref]['required'] = $positions[$ref]['required'] || $required;
                    if (preg_match('/^Column \d+$/', $positions[$ref]['header'])) { // the identifier without a name
                        $positions[$ref] = ['header' => $label, 'hint' => $hint, 'label' => $label] + $positions[$ref];
                    }

                    return;
                }
                $positions[$ref] = ['header' => $label !== '' ? $label : 'Column '.($ref + 1), 'required' => $required, 'hint' => $hint, 'label' => $label];

                return;
            }
            $key = mb_strtolower(trim($ref));
            if ($key === '') {
                return;
            }
            if (isset($columns[$key])) {
                $columns[$key]['required'] = $columns[$key]['required'] || $required;

                return;
            }
            $columns[$key] = ['header' => $ref, 'required' => $required, 'hint' => $hint, 'label' => $label];
        };
        $isRef = static fn (mixed $ref): bool => \is_int($ref) || (\is_string($ref) && $ref !== '');

        $match = $template->resolver()['match'];
        $idColumn = $match['settings']['column'] ?? null;
        if ($isRef($idColumn)) {
            $hint = new ColumnHint();
            $hint->note('Identifies the object: rows with a known value update it, others create a new one.');
            $label = $this->strategies->has($match['type']) ? $this->strategies->get($match['type'])->identifierLabel($match['settings']) : (string) $idColumn;
            $add($idColumn, true, $hint, $label);
        }

        foreach ($template->mappings() as $mapping) {
            $hint = new ColumnHint();
            if ($this->targets->has($mapping['target']['type'])) {
                $target = $this->targets->get($mapping['target']['type']);
                if ($target instanceof SheetHintInterface) {
                    $target->sheetHint($mapping['target']['settings'], $class, $hint);
                }
            }
            foreach ($mapping['operators'] as $operator) {
                $op = $this->operators->has($operator['type']) ? $this->operators->get($operator['type']) : null;
                if ($op instanceof SheetHintInterface) {
                    $op->sheetHint($operator['settings'], $class, $hint);
                }
                if ($operator['type'] === 'explode' && $hint->list !== null) {
                    $hint->strict = false;
                    $hint->note(\sprintf('Several values: separate them with %s.', (string) ($operator['settings']['separator'] ?? '|') ?: '|'));
                }
            }
            foreach ($this->providers as $provider) {
                $provider->hint($mapping, $template, $hint);
            }
            if ($mapping['hint'] !== '') {
                $hint->note($mapping['hint']);
            }
            $required = $mapping['required'] !== false;
            if ($mapping['required'] === 'new') {
                $hint->note('Required for new objects.');
            }
            $named = array_values(array_filter($mapping['columns'], $isRef));
            foreach ($named as $column) {
                // the hint belongs to a single column; several columns of one mapping just get a note
                $add($column, $required, \count($named) === 1 ? $hint : self::noted('Part of "'.$mapping['label'].'".'), $mapping['label']);
            }
            foreach ($mapping['operators'] as $operator) {
                if ($operator['type'] === 'quantityValue' && ($operator['settings']['unitSource'] ?? '') === 'column' && $isRef($operator['settings']['unitColumn'] ?? null)) {
                    $add($operator['settings']['unitColumn'], false, self::noted('The unit of "'.$mapping['label'].'", e.g. kg.'), $mapping['label'].' unit');
                }
            }
        }
        $folder = $template->resolver()['folder'];
        if (($folder['type'] ?? '') === 'column' && $isRef($folder['column'] ?? null)) {
            $add($folder['column'], false, self::noted('Folder of new objects, below '.($folder['path'] ?: '/').'. Use / for sub-folders.'), 'Folder');
        }
        $keyColumn = $template->resolver()['key']['column'] ?? null;
        if ($isRef($keyColumn)) {
            $add($keyColumn, true, self::noted('The object key (name in the tree) of new objects.'), 'Key');
        }

        if ($positions === []) {
            return array_values($columns);
        }
        $ordered = [];
        for ($i = 0, $last = max(array_keys($positions)); $i <= $last; ++$i) {
            $ordered[] = $positions[$i] ?? ['header' => 'Column '.($i + 1).' (not imported)', 'required' => false, 'hint' => new ColumnHint(), 'label' => ''];
        }

        return [...$ordered, ...array_values($columns)];
    }

    public function build(Template $template): string
    {
        $columns = $this->columns($template);
        $book = new Spreadsheet();
        $book->getProperties()->setCreator('Catlyn Data Import')->setTitle($template->name);

        $data = $book->getActiveSheet();
        $data->setTitle(self::sheetTitle((string) ($template->source()['sheet'] ?: 'Data')));
        // A template without a header row reads data from row 1: the sheet then has no header row either, and the column
        // names are notes on the first row's cells (and listed by column letter in the instructions).
        $headerRow = (int) $template->source()['headerRow'];
        $firstRow = $headerRow + 1;
        $lists = null;
        $listColumn = 0;

        foreach ($columns as $i => $column) {
            $letter = Coordinate::stringFromColumnIndex($i + 1);
            $title = $column['header'].($column['required'] && !str_ends_with($column['header'], '*') ? ' *' : '');
            $cell = $letter.max(1, $headerRow);
            if ($headerRow > 0) {
                $data->setCellValue($cell, $title);
            }
            $data->getColumnDimension($letter)->setWidth(max(12, min(40, mb_strlen($column['header']) + 6)));
            $hint = $column['hint'];
            $notes = $headerRow > 0 ? $hint->notes : [$title, ...$hint->notes];
            if ($notes !== []) {
                $comment = $data->getComment($cell);
                $comment->getText()->createTextRun(implode("\n", $notes));
                $comment->setWidth('260pt');
                $comment->setHeight('90pt');
            }
            $range = $letter.$firstRow.':'.$letter.($headerRow + self::ROWS);
            if ($hint->list !== null && $hint->list !== []) {
                $lists ??= $this->listsSheet($book);
                $listLetter = Coordinate::stringFromColumnIndex(++$listColumn);
                $lists->setCellValue($listLetter.'1', $column['header']);
                foreach (array_values($hint->list) as $n => $value) {
                    $lists->setCellValueExplicit($listLetter.($n + 2), $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
                $this->validate($data, $range, DataValidation::TYPE_LIST, \sprintf("'Lists'!\$%s\$2:\$%s\$%d", $listLetter, $listLetter, \count($hint->list) + 1), null, $hint->strict, $hint->strict ? 'Pick a value from the list.' : 'This value is not in the list. Is it spelled right?');
            } elseif ($hint->number) {
                $min = $hint->min ?? -1e15;
                $max = $hint->max ?? 1e15;
                $this->validate($data, $range, $hint->integer ? DataValidation::TYPE_WHOLE : DataValidation::TYPE_DECIMAL, (string) $min, (string) $max, true, ucfirst(substr(\Catlyn\DataImportBundle\Mapping\Values::numberRule($hint->min, $hint->max, $hint->integer), 7)).' is expected.');
            }
        }
        if ($headerRow > 0) {
            $header = $data->getStyle('A'.$headerRow.':'.Coordinate::stringFromColumnIndex(max(1, \count($columns))).$headerRow);
            $header->getFont()->setBold(true);
            $header->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8EEFB');
            $data->freezePane('A'.$firstRow);
        }
        if ($headerRow > 1) {
            $data->setCellValue('A1', $template->name);
        }

        $this->instructions($book, $template, $columns);
        $book->setActiveSheetIndex(0);

        $stream = fopen('php://temp', 'r+');
        (new Xlsx($book))->save($stream);
        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return $content;
    }

    private function validate(Worksheet $sheet, string $range, string $type, string $formula1, ?string $formula2, bool $strict, string $error): void
    {
        $validation = new DataValidation();
        $validation->setType($type);
        $validation->setFormula1($formula1);
        if ($formula2 !== null) {
            $validation->setOperator(DataValidation::OPERATOR_BETWEEN);
            $validation->setFormula2($formula2);
        }
        $validation->setAllowBlank(true);
        $validation->setShowDropDown(true);
        $validation->setShowErrorMessage(true);
        $validation->setErrorStyle($strict ? DataValidation::STYLE_STOP : DataValidation::STYLE_WARNING);
        $validation->setErrorTitle('Check the value');
        $validation->setError($error);
        $sheet->setDataValidation($range, $validation);
    }

    private function listsSheet(Spreadsheet $book): Worksheet
    {
        $lists = $book->createSheet();
        $lists->setTitle('Lists');
        $lists->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        return $lists;
    }

    /** @param list<array{header: string, required: bool, hint: ColumnHint, label: string}> $columns */
    private function instructions(Spreadsheet $book, Template $template, array $columns): void
    {
        $sheet = $book->createSheet(1);
        $sheet->setTitle('Instructions');
        $dataSheet = self::sheetTitle((string) ($template->source()['sheet'] ?: 'Data'));
        $rows = [
            [$template->name],
            [$template->description],
            [],
            ['How to', (int) $template->source()['headerRow'] > 0
                ? \sprintf('Fill in one row per object in the "%s" sheet. Columns marked * are required. Keep the header row as it is.', $dataSheet)
                : \sprintf('Fill in one row per object in the "%s" sheet, starting in row 1: this file has no header row. The columns are in the order listed below (A, B, ...); columns marked * are required.', $dataSheet)],
            ['Empty cells', 'An empty cell keeps the current value of an existing object (unless the template clears it).'],
            ['Dropdowns', 'Columns with a list only accept its values. Values pasted into Excel skip its check; the import still refuses wrong values and tells you which row and why.'],
            ['Import', 'Upload the filled-in file in Catlyn: Data Import, this template, Source. Then Preview, and Start import.'],
            [],
            ['Column', 'Required', 'What to enter', 'Allowed values'],
        ];
        foreach ($columns as $i => $column) {
            $hint = $column['hint'];
            $what = $hint->notes;
            if ($hint->number && $what === []) {
                $what[] = 'A number.';
            }
            $rows[] = [
                ((int) $template->source()['headerRow'] > 0 ? '' : Coordinate::stringFromColumnIndex($i + 1).': ').$column['header'],
                $column['required'] ? 'Yes' : '',
                implode(' ', $what),
                $hint->list !== null ? (\count($hint->list) > 15 ? \sprintf('%d values, see the dropdown', \count($hint->list)) : implode(', ', $hint->list)) : '',
            ];
        }
        $sheet->fromArray($rows, null, 'A1', true);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A4:A7')->getFont()->setBold(true);
        $sheet->getStyle('A9:D9')->getFont()->setBold(true);
        $sheet->getColumnDimension('A')->setWidth(28);
        $sheet->getColumnDimension('B')->setWidth(90);
        $sheet->getColumnDimension('C')->setWidth(60);
        $sheet->getColumnDimension('D')->setWidth(50);
        $sheet->getStyle('B4:D'.(\count($rows)))->getAlignment()->setWrapText(true);
    }

    private static function noted(string $note): ColumnHint
    {
        $hint = new ColumnHint();
        $hint->note($note);

        return $hint;
    }

    private static function sheetTitle(string $title): string
    {
        $title = trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title));

        return mb_substr($title !== '' ? $title : 'Data', 0, 31);
    }
}
