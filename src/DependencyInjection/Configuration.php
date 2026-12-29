<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

final class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('catlyn_data_import');
        $tree->getRootNode()
            ->children()
                ->scalarNode('transport_dsn')
                    ->info('Messenger transport of the imports and asset downloads. Run a worker: bin/console messenger:consume catlyn_data_import')
                    ->defaultValue('doctrine://default?queue_name=catlyn_data_import')
                ->end()
                ->scalarNode('storage_dir')
                    ->info('Uploaded files and the file of each run')
                    ->defaultValue('%kernel.project_dir%/var/catlyn-data-import')
                ->end()
                ->arrayNode('source_dirs')
                    ->info('Folders a template may read files on the server from (source "File on the server"). Files elsewhere are refused; an empty list turns that source off.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['%kernel.project_dir%/var/import'])
                ->end()
                ->booleanNode('allow_private_urls')
                    ->info('Allow downloads (source URLs and asset URLs) from private and local networks, e.g. an ERP on the intranet. Off by default, so a template or a file cannot make the server fetch internal addresses.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('assets_in_background')
                    ->info('Download assets from URLs through Messenger (true) or during the import (false)')
                    ->defaultTrue()
                ->end()
                ->integerNode('keep_runs')
                    ->info('Runs kept per template (with their log and file); older ones are removed by the maintenance job')
                    ->defaultValue(30)->min(1)
                ->end()
            ->end();

        return $tree;
    }
}
