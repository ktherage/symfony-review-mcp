<?php

declare(strict_types=1);

namespace Ktherage\SymfonyReviewMcp;

use Ktherage\SymfonyReviewMcp\Command\BuildCommand;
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
use Symfony\Component\Cache\Adapter\FilesystemTagAwareAdapter;
use Symfony\Component\Console\ConsoleBundle;
use Symfony\Component\DependencyInjection\Kernel\AbstractKernel;
use Symfony\Component\DependencyInjection\Kernel\KernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\CachingHttpClient;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Component\WebLink\HttpHeaderParser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\env;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

class Kernel extends AbstractKernel
{
    use KernelTrait;

    /**
     * @return array<class-string, array{"all": true}>
     */
    private function getBundlesDefinition(): array
    {
        return [
            ConsoleBundle::class => ['all' => true],
            McpBundle::class => ['all' => true],
            MonologBundle::class => ['all' => true],
        ];
    }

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
                    '$collectionName' => env('QDRANT_COLLECTION'),
                    '$endpoint' => env('QDRANT_DSN'),
                    '$httpClient' => service(LoggedHttpClient::class),
                    '$embeddingsDimension' => env('int:EMBEDDING_DIMENSIONS'),
                    '$embeddingsDistance' => 'Cosine',
                ])

            ->set(VectorizerInterface::class, Vectorizer::class)
                ->autowire()
                ->args([
                    '$model' => env('EMBEDDING_MODEL'),
                ])

            ->set(ModelCatalogInterface::class, ModelCatalog::class)
                ->args([
                    '$additionalModels' => [
                        // Exact-name key; the dumped container resolves this env key at runtime.
                        (string) env('EMBEDDING_MODEL') => [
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
            ->set('http_cache', FilesystemTagAwareAdapter::class)
                ->args([
                    '$namespace' => 'http_cache',
                    '$directory' => $this->getProjectDir().'/var/',
                    '$defaultLifetime' => 0,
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

            ->set('cached.github.http_client', CachingHttpClient::class)
                ->args([
                    '$client' => service(LoggedHttpClient::class),
                    '$cache' => service('http_cache'),
                    '$sharedCache' => false,
                    // Also caps the TTL set by the fetchers.
                    '$maxTtl' => env('int:GITHUB_REVIEW_TTL'),
                ])
                ->call('setLogger', [service(LoggerInterface::class)])
            ->set('github.http_client', ScopingHttpClient::class)
                ->factory(ScopingHttpClient::forBaseUri(...))
                ->args([
                    '$client' => service('cached.github.http_client'),
                    '$baseUri' => 'https://api.github.com/',
                    '$defaultOptions' => [
                        'headers' => [
                            'Accept' => 'application/vnd.github+json',
                            'X-GitHub-Api-Version' => '2026-03-10',
                        ],
                        'auth_bearer' => env('default::GITHUB_TOKEN'),
                    ],
                ])

            ->set(HttpHeaderParser::class)

            ->set(PullsFetcher::class)
                ->autowire()
                ->args([
                    '$client' => service('github.http_client'),
                    '$cacheTtl' => env('int:GITHUB_PULL_REQUEST_TTL'),
                ])

            ->set(ReviewsFetcher::class)
                ->autowire()
                ->args([
                    '$client' => service('github.http_client'),
                    '$cacheTtl' => env('int:GITHUB_REVIEW_TTL'),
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
                // No stdout/stderr handler: stdout carries the MCP stdio protocol. `docker compose logs cli` tails this file.
            ],
        ]);
    }
}
