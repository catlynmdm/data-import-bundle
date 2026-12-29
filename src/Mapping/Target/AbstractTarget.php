<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Mapping\Target;

use Catlyn\DataImportBundle\Exception\InvalidTemplateException;
use Catlyn\DataImportBundle\Mapping\ColumnHint;
use Catlyn\DataImportBundle\Mapping\FieldConverter;
use Catlyn\DataImportBundle\Mapping\FieldLookup;
use Catlyn\DataImportBundle\Mapping\TargetInterface;
use Catlyn\DataImportBundle\Sheet\ObjectValueList;
use Catlyn\Model\DataObject\ClassDefinition;
use Catlyn\Model\DataObject\ClassDefinition\Data;
use Catlyn\Tool;

abstract class AbstractTarget implements TargetInterface
{
    public function validate(array $settings, ClassDefinition $class): void
    {
    }

    /**
     * The field definition, also of a localized field.
     *
     * @return array{0: Data, 1: bool} the field and whether it is localized
     */
    protected static function field(ClassDefinition $class, string $name): array
    {
        return FieldLookup::find($class, $name)
            ?? throw new InvalidTemplateException(\sprintf('Class "%s" has no field "%s".', $class->getName(), $name));
    }

    protected static function language(string $language, bool $localized): ?string
    {
        if (!$localized) {
            return null;
        }
        if ($language !== '') {
            if (!\in_array($language, Tool::getValidLanguages(), true)) {
                throw new InvalidTemplateException(\sprintf('"%s" is not one of the system languages (%s).', $language, implode(', ', Tool::getValidLanguages())));
            }

            return $language;
        }

        return Tool::getDefaultLanguage() ?? (Tool::getValidLanguages()[0] ?? 'en');
    }

    /** @param array<string, mixed> $settings */
    protected static function keepEmpty(array $settings): bool
    {
        return ($settings['emptyCell'] ?? 'keep') !== 'clear';
    }

    /** What the sheet shows for a field: options, Yes/No, number limits. */
    public static function hintForField(Data $field, FieldConverter $converter, ColumnHint $hint, ?ObjectValueList $lists = null): void
    {
        $options = $converter->optionLabels($field);
        if ($options !== null) {
            $hint->list = $options;
            if ($field instanceof Data\Multiselect) {
                $hint->strict = false;
                $hint->note('Several values: separate them with |.');
            }
        } elseif ($field instanceof Data\Checkbox || $field instanceof Data\BooleanSelect) {
            $hint->list = ['Yes', 'No'];
        } elseif ($field instanceof Data\Numeric) {
            $hint->number = true;
            $hint->integer = $field->getInteger();
            $hint->min = $field->getMinValue() ?? ($field->getUnsigned() ? 0.0 : $hint->min);
            $hint->max = $field->getMaxValue() ?? $hint->max;
        } elseif ($field instanceof Data\Date || $field instanceof Data\Datetime) {
            $hint->date = true;
            $hint->note('A date, e.g. 2026-12-31.');
        } elseif ($field instanceof Data\AbstractQuantityValue) {
            $unit = $field->getDefaultUnit() ? \Catlyn\DataImportBundle\Mapping\Operator\QuantityValueOperator::unit((string) $field->getDefaultUnit()) : null;
            $hint->note($unit ? \sprintf('A number in %s (or a number and unit, e.g. 12 %1$s).', $unit->getAbbreviation()) : 'A number and its unit, e.g. 12 kg.');
        } elseif ($field instanceof Data\Input && $field->getColumnLength() > 0) {
            $hint->note(\sprintf('At most %d characters.', $field->getColumnLength()));
        } elseif ($field instanceof Data\ManyToOneRelation || $field instanceof Data\ManyToManyObjectRelation || $field instanceof Data\ManyToManyRelation) {
            $classes = method_exists($field, 'getClasses') ? array_values(array_filter(array_map(static fn ($c) => (string) ($c['classes'] ?? ''), $field->getClasses()))) : [];
            $many = !$field instanceof Data\ManyToOneRelation;
            if ($lists !== null && \count($classes) === 1 && ($keys = $lists->values('field', $classes[0], 'key')) !== null) {
                $hint->list = $keys;
                $hint->strict = !$many;
            }
            $hint->note($many ? 'Object keys, paths or ids, several separated with |.' : 'Object key, path or id.');
        }
    }
}
