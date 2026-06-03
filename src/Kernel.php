<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp;

use Ktherage\SymfonyReviewMcp\Command\BuildCommand;
use Ktherage\SymfonyReviewMcp\HTTP\CachedHttpClient;
use Ktherage\SymfonyReviewMcp\HTTP\GithubHttpClient;
use Ktherage\SymfonyReviewMcp\HTTP\LoggedHttpClient;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\PullsFetcher;
use Ktherage\SymfonyReviewMcp\RAG\Fetcher\ReviewsFetcher;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\AI\Platform\Bridge\Ollama\ModelCatalog;
use Symfony\AI\Platform\Bridge\Ollama\Ollama;
use Symfony\AI\Platform\Bridge\Ollama\PlatformFactory;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\Platform;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Store\Bridge\Qdrant\Store;
use Symfony\AI\Store\Bridge\Qdrant\StoreFactory;
use Symfony\AI\Store\Document\Vectorizer;
use Symfony\AI\Store\Document\VectorizerInterface;
use Symfony\AI\Store\Retriever;
use Symfony\AI\Store\RetrieverInterface;
use Symfony\AI\Store\StoreInterface;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Console\ConsoleBundle;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

class Kernel extends AbstractKernel
{
    use KernelTrait;

    /**
     * @return array<class-string, array{"all": true}>
     *
     * @phpstan-ignore method.unused (Used in KernelTrait.)
     */
    private function getBundlesDefinition(): array
    {
        return [
            ConsoleBundle::class => ['all' => true],
            McpBundle::class => ['all' => true],
            MonologBundle::class => ['all' => true],
        ];
    }

    /**
     * @phpstan-ignore method.unused (Used in KernelTrait.)
     */
    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->services()
            ->load('Ktherage\\SymfonyReviewMcp\\', __DIR__.'/')
                ->autoconfigure()
                ->autowire()
                ->bind('$storageDirectory', $this->getProjectDir().'/var/dataset')
                ->bind('$datasetDirectory', $this->getProjectDir().'/var/dataset')

            ->set(StoreInterface::class, Store::class)
                ->autowire()
                ->factory(StoreFactory::create(...))
                ->args([
                    '$collectionName' => 'reviews',
                    '$endpoint' => env('QDRANT_DSN'),
                    '$httpClient' => service(LoggedHttpClient::class),
                    '$embeddingsDimension' => 768,
                    '$embeddingsDistance' => 'Cosine',
                ])

            ->set(VectorizerInterface::class, Vectorizer::class)
                ->autowire()
                ->args([
                    '$model' => 'hf.co/ggml-org/embeddinggemma-300m-qat-q8_0-GGUF:Q8_0',
                ])

            ->set(ModelCatalogInterface::class, ModelCatalog::class)
                ->args([
                    '$additionalModels' => [
                        'hf.co/ggml-org/embeddinggemma-300m-qat-q8_0-GGUF' => [
                            'class' => Ollama::class,
                            'capabilities' => [Capability::EMBEDDINGS],
                        ],
                    ],
                ])

            ->set(PlatformInterface::class, Platform::class)
                ->autowire()
                ->factory(PlatformFactory::create(...))
                ->args([
                    '$endpoint' => env('OLLAMA_DSN'),
                ])

            ->set(RetrieverInterface::class, Retriever::class)
                ->autowire()

            // HTTP Caching
            ->set('http_cache', FilesystemAdapter::class)
                ->args([
                    '$namespace' => 'http_cache',
                    '$directory' => $this->getProjectDir().'/var/',
                    '$defaultLifetime' => 3600 * 24 * 365,
                ])

            // HTTP Clients & decorators
            ->set(HttpClientInterface::class)
                ->factory(HttpClient::create(...))
            ->set(LoggedHttpClient::class)
                ->decorate(HttpClientInterface::class, priority: 1)
                ->args([
                    '$client' => service('.inner'),
                    '$logger' => service(LoggerInterface::class),
                ])

            ->set('cached.github.http_client', CachedHttpClient::class)
                ->decorate(LoggedHttpClient::class, priority: 1)
                ->args([
                    '$client' => service('.inner'),
                    '$cache' => service('http_cache'),
                    '$logger' => service(LoggerInterface::class),
                    '$blacklistedPatterns' => env('json:BLACKLISTED_PATTERN'),
                ])
            ->set(GithubHttpClient::class)
                ->decorate('cached.github.http_client', priority: 1)
                ->args([
                    '$client' => service('.inner'),
                    '$githubToken' => env('GITHUB_TOKEN'),
                ])

            ->set(PullsFetcher::class)
                ->autowire()
                ->args([
                    '$client' => service(GithubHttpClient::class),
                ])

            ->set(ReviewsFetcher::class)
                ->autowire()
                ->args([
                    '$client' => service(GithubHttpClient::class),
                ])

            ->set(BuildCommand::class)
                ->autowire()
                ->public()
        ;

        // extensions
        $container->extension('mcp', [
            'app' => 'Symfony Reviewer Server',
            'version' => env('APP_VERSION'),
            'description' => 'Provider of matching diff, members or contributors passed code reviews done on https://github.com/symfony/symfony',
            'instructions' => 'This Symfony Reviewer Server provides access to matching diff, members or contributors passed code reviews done on https://github.com/symfony/symfony. Use the tools to retrieve reviews matching a diff or matching a reviewer symfony reviewer (Member, contributor, or by github name) to get examples of good reviews.',
            'client_transports' => [
                'stdio' => true,
                'http' => false,
            ],
            'discovery' => [
                'scan_dirs' => ['src/MCP'],
            ],

            // HTTP transport configuration (optional)
            //            'http' => [
            //                'path' => '/_mcp',
            //                'session' => [
            //                    'store' => 'file',
            //                    'directory' => '%kernel.cache_dir%/sessions',
            //                    'ttl' => 3600,
            //                ]
            //            ]
        ]);
        $container->extension('monolog', [
            'handlers' => [
                'file_handler' => [
                    'type' => 'stream',
                    'path' => '%kernel.logs_dir%/%kernel.environment%.log',
                    'level' => 'dev' === $this->getEnvironment() ? LogLevel::DEBUG : LogLevel::INFO,
                ],
                'stream_handler' => [
                    'type' => 'stream',
                    'path' => 'php://stdout',
                    'level' => 'dev' === $this->getEnvironment() ? LogLevel::DEBUG : LogLevel::INFO,
                ],
            ],
        ]);
    }
}
