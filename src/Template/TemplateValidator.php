<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\Template;

use Catlyn\DataImportBundle\Exception\InvalidTemplateException;
use Catlyn\DataImportBundle\Mapping\OperatorRegistry;
use Catlyn\DataImportBundle\Mapping\TargetRegistry;
use Catlyn\DataImportBundle\Resolver\MatchStrategyRegistry;
use Catlyn\DataImportBundle\Resolver\Resolver;
use Catlyn\DataImportBundle\Schedule\CronExpression;

/**
 * Checks a template before it is saved or run, so problems show up in the editor and not in the middle of an import.
 */
class TemplateValidator
{
    public function __construct(
        private readonly OperatorRegistry $operators,
        private readonly TargetRegistry $targets,
        private readonly MatchStrategyRegistry $strategies,
    ) {
    }

    /** @return list<string> */
    public function problems(Template $template): array
    {
        $problems = [];
        $class = Resolver::classDefinition($template->className);
        if ($class === null) {
            $problems[] = trim($template->className) === ''
                ? 'Choose the class of the objects.'
                : \sprintf('Choose the class of the objects (class "%s" not found).', $template->className);
        }

        $source = $template->source();
        if (!\in_array($source['type'], TemplateConfig::SOURCE_TYPES, true)) {
            $problems[] = \sprintf('Unknown source type "%s".', $source['type']);
        }
        if (!\in_array($source['format'], TemplateConfig::FORMATS, true)) {
            $problems[] = \sprintf('Unknown file format "%s".', $source['format']);
        }
        if ($source['type'] === 'path' && trim((string) $source['path']) === '') {
            $problems[] = 'Source: enter the path of the file on the server.';
        }
        if ($source['type'] === 'url' && !preg_match('#^https?://\S+$#i', (string) $source['url'])) {
            $problems[] = 'Source: enter the URL of the file (http:// or https://).';
        }

        $resolver = $template->resolver();
        if (!$this->strategies->has($resolver['match']['type'])) {
            $problems[] = \sprintf('Resolver: unknown match strategy "%s".', $resolver['match']['type']);
        } else {
            foreach ($this->strategies->get($resolver['match']['type'])->settings() as $setting) {
                $value = $resolver['match']['settings'][$setting->name] ?? null;
                if ($setting->required && ($value === null || $value === '')) {
                    $problems[] = \sprintf('Resolver: set "%s" of "%s".', $setting->label, $this->strategies->get($resolver['match']['type'])->label());
                }
            }
        }
        if (!\in_array($resolver['publish'], TemplateConfig::PUBLISH, true)) {
            $problems[] = 'Resolver: publishing must be always, never or keep.';
        }
        if (!$resolver['create'] && !$resolver['update']) {
            $problems[] = 'Resolver: allow creating new objects, updating existing ones, or both.';
        }
        if ($resolver['folder']['type'] === 'column' && ($resolver['folder']['column'] ?? '') === '') {
            $problems[] = 'Resolver: choose the column with the folder of new objects.';
        }

        foreach ($template->mappings() as $i => $mapping) {
            $name = $mapping['label'] !== '' ? $mapping['label'] : 'Mapping '.($i + 1);
            $hasStatic = false;
            foreach ($mapping['operators'] as $operator) {
                if (!$this->operators->has($operator['type'])) {
                    $problems[] = \sprintf('%s: unknown operator "%s".', $name, $operator['type']);
                }
                $hasStatic = $hasStatic || $operator['type'] === 'static';
            }
            if ($mapping['columns'] === [] && !$hasStatic) {
                $problems[] = \sprintf('%s: choose a column (or add a "Fixed value" operator).', $name);
            }
            if (!$this->targets->has($mapping['target']['type'])) {
                $problems[] = \sprintf('%s: unknown target "%s".', $name, $mapping['target']['type']);
            } elseif ($class !== null) {
                try {
                    $this->targets->get($mapping['target']['type'])->validate($mapping['target']['settings'], $class);
                } catch (InvalidTemplateException $e) {
                    $problems[] = $name.': '.$e->getMessage();
                }
            }
        }

        $cron = $template->cron();
        if ($cron !== '') {
            if (!CronExpression::isValid($cron)) {
                $problems[] = \sprintf('Schedule: "%s" is not a valid cron expression.', $cron);
            } elseif ($source['type'] === 'upload') {
                $problems[] = 'Schedule: scheduled imports need a file on the server or a URL as the source (an upload can\'t change by itself).';
            }
        }

        return $problems;
    }

    public function assertValid(Template $template): void
    {
        $problems = $this->problems($template);
        if ($problems !== []) {
            throw new InvalidTemplateException('The template can\'t be used yet:', $problems);
        }
    }
}
