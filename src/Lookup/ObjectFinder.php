<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Lookup;

use Catlyn\DataImportBundle\Exception\InvalidTemplateException;
use Catlyn\DataImportBundle\Mapping\FieldLookup;
use Catlyn\Model\DataObject;
use Catlyn\Model\DataObject\ClassDefinition;
use Catlyn\Model\DataObject\Concrete;

/**
 * Finds data objects by id, by full path or by the value of a field (also localized fields). Results are cached for
 * the length of a batch; call reset() between batches.
 */
class ObjectFinder
{
    /** @var array<string, list<int>> */
    private array $cache = [];

    public function reset(): void
    {
        $this->cache = [];
    }

    /**
     * @param string $by "id", "path" or "field"
     *
     * @return list<Concrete> usually one; several when the field value is not unique
     */
    public function find(string $value, string $by, ?string $className = null, ?string $field = null, ?string $language = null, bool $unpublished = true): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }
        $cacheKey = implode("\0", [$by, $className, $field, $language, $value]);
        if (isset($this->cache[$cacheKey])) {
            return $this->load($this->cache[$cacheKey], $className);
        }

        $ids = match ($by) {
            'id' => ctype_digit($value) ? [(int) $value] : [],
            'path' => ($o = DataObject::getByPath($value)) instanceof Concrete ? [(int) $o->getId()] : [],
            default => $this->byField($value, $className, $field, $language, $unpublished),
        };
        $this->cache[$cacheKey] = $ids;

        return $this->load($ids, $className);
    }

    /** @return list<int> */
    private function byField(string $value, ?string $className, ?string $field, ?string $language, bool $unpublished): array
    {
        if (!$className || !$field) {
            throw new InvalidTemplateException('To find objects by a field, choose the class and the field.');
        }
        $class = ClassDefinition::getByName($className) ?? throw new InvalidTemplateException(\sprintf('Class "%s" not found.', $className));
        $listingClass = '\\Catlyn\\Model\\DataObject\\'.ucfirst($class->getName()).'\\Listing';
        /** @var DataObject\Listing\Concrete $listing */
        $listing = new $listingClass();
        $listing->setUnpublished($unpublished);
        $found = FieldLookup::find($class, $field);
        $isLocalized = $found[1] ?? false;
        if ($found === null && !\in_array($field, ['key', 'o_key'], true)) {
            throw new InvalidTemplateException(\sprintf('Class "%s" has no field "%s".', $className, $field));
        }
        if ($isLocalized && $language) {
            $listing->setLocale($language);
        }
        $column = \in_array($field, ['key', 'o_key'], true) ? 'key' : $field;
        $listing->setCondition('`'.str_replace('`', '', $column).'` = ?', [$value]);
        $listing->setLimit(20);

        return array_map('intval', $listing->loadIdList());
    }

    /**
     * @param list<int> $ids
     *
     * @return list<Concrete>
     */
    private function load(array $ids, ?string $className): array
    {
        $out = [];
        foreach ($ids as $id) {
            $object = DataObject::getById($id);
            if ($object instanceof Concrete && ($className === null || $className === '' || strcasecmp($object->getClassName(), $className) === 0)) {
                $out[] = $object;
            }
        }

        return $out;
    }
}
