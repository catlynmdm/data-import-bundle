<?php

declare(strict_types=1);

namespace Catlyn\DataImportBundle\DependencyInjection;

use Catlyn\DataImportBundle\Message\DownloadAssets;
use Catlyn\DataImportBundle\Message\PrepareRun;
use Catlyn\DataImportBundle\Message\ProcessBatch;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

final class CatlynDataImportExtension extends Extension implements PrependExtensionInterface
{
    public const TRANSPORT = 'catlyn_data_import';

    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration(new Configuration(), $configs);
        foreach ($config as $key => $value) {
            $container->setParameter('catlyn_data_import.'.$key, $value);
        }

        // Downloads go through this client: without allow_private_urls it refuses private, local and reserved
        // addresses, also after a redirect.
        if ($config['allow_private_urls']) {
            $container->setAlias('catlyn_data_import.http_client', 'http_client');
        } else {
            $container->register('catlyn_data_import.http_client', NoPrivateNetworkHttpClient::class)
                ->setArguments([new Reference('http_client')]);
        }

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.yaml');
    }

    public function prepend(ContainerBuilder $container): void
    {
        $dsn = 'doctrine://default?queue_name=catlyn_data_import';
        foreach ($container->getExtensionConfig('catlyn_data_import') as $c) {
            $dsn = $c['transport_dsn'] ?? $dsn;
        }

        $container->prependExtensionConfig('framework', [
            'messenger' => [
                'transports' => [
                    self::TRANSPORT => ['dsn' => $dsn, 'retry_strategy' => ['max_retries' => 2, 'delay' => 5000, 'multiplier' => 3]],
                ],
                'routing' => [
                    PrepareRun::class => self::TRANSPORT,
                    ProcessBatch::class => self::TRANSPORT,
                    DownloadAssets::class => self::TRANSPORT,
                ],
            ],
        ]);

        if ($container->hasExtension('doctrine_migrations')) {
            $container->prependExtensionConfig('doctrine_migrations', [
                'migrations_paths' => ['Catlyn\\DataImportBundle\\Migrations' => \dirname(__DIR__).'/Migrations'],
            ]);
        }
        if ($container->hasExtension('monolog')) {
            $container->prependExtensionConfig('monolog', ['channels' => ['catlyn_data_import']]);
        }
    }
}
