<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Mapping;

use Catlyn\Model\DataObject\ClassDefinition;
use Catlyn\Model\DataObject\ClassDefinition\Data;

/**
 * Finds a field of a class and says whether it is localized.
 *
 * ClassDefinition::getFieldDefinition() also returns the fields inside "localizedfields", so its result alone does
 * not tell a localized field from a plain one: only the top-level field list does.
 */
final class FieldLookup
{
    /** @return array{0: Data, 1: bool}|null the field and whether it is localized, null if the class has no such field */
    public static function find(ClassDefinition $class, string $name): ?array
    {
        if ($name === '') {
            return null;
        }
        $topLevel = $class->getFieldDefinitions();
        $field = $topLevel[$name] ?? null;
        if ($field instanceof Data && !$field instanceof Data\Localizedfields) {
            return [$field, false];
        }
        $localized = $topLevel['localizedfields'] ?? null;
        if ($localized instanceof Data\Localizedfields && ($field = $localized->getFieldDefinition($name)) instanceof Data) {
            return [$field, true];
        }

        return null;
    }

    public static function isLocalized(ClassDefinition $class, string $name): bool
    {
        return self::find($class, $name)[1] ?? false;
    }
}
