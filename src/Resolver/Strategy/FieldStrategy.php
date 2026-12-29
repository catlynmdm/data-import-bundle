<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Resolver\Strategy;

use Catlyn\DataImportBundle\Exception\ValueRefusedException;
use Catlyn\DataImportBundle\Import\RowContext;
use Catlyn\DataImportBundle\Lookup\ObjectFinder;
use Catlyn\DataImportBundle\Mapping\FieldLookup;
use Catlyn\DataImportBundle\Mapping\SettingsField;
use Catlyn\Model\DataObject\Concrete;

/** The object whose field (e.g. sku) has the value of a column. New objects get that value. */
final class FieldStrategy extends AbstractStrategy
{
    public function __construct(private readonly ObjectFinder $finder)
    {
    }

    public static function type(): string
    {
        return 'field';
    }

    public function label(): string
    {
        return 'By a field value';
    }

    public function settings(): array
    {
        return [
            new SettingsField('column', 'Column', 'column', required: true),
            new SettingsField('field', 'Field', 'field', required: true),
            new SettingsField('language', 'Language', 'language', help: 'For a localized field.'),
            new SettingsField('label', 'Name in messages', 'text', help: 'e.g. SKU: "SKU A-1 not imported: ..." Empty: the column name.'),
        ];
    }

    public function identifier(array $settings, RowContext $context): string
    {
        return $this->cell($settings, $context);
    }

    public function find(string $identifier, array $settings, RowContext $context): ?Concrete
    {
        $found = $this->finder->find($identifier, 'field', $context->template->className, (string) ($settings['field'] ?? ''), (string) ($settings['language'] ?? '') ?: null);
        if (\count($found) > 1) {
            throw new ValueRefusedException(\sprintf('matches %d objects (ids %s), make the value unique', \count($found), implode(', ', array_map(static fn ($o) => $o->getId(), $found))));
        }

        return $found[0] ?? null;
    }

    public function prepareNew(Concrete $object, string $identifier, array $settings, RowContext $context): void
    {
        $field = (string) ($settings['field'] ?? '');
        if ($field === '' || \in_array($field, ['key', 'o_key'], true)) {
            return;
        }
        $localized = FieldLookup::isLocalized($object->getClass(), $field);
        $object->set($field, $identifier, $localized ? ((string) ($settings['language'] ?? '') ?: \Catlyn\Tool::getDefaultLanguage()) : null);
    }
}
