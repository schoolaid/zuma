<?php

namespace SchoolAid\Zuma\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Orchestra\Testbench\TestCase;
use SchoolAid\Zuma\Client;
use SchoolAid\Zuma\Facades\Zuma;
use SchoolAid\Zuma\ZumaServiceProvider;

/**
 * Offline coverage of the Laravel APIs this package calls: the service
 * provider (config merge + the 'zuma' singleton), the facade, and the token
 * cache through the real Cache facade (array store). HTTP goes to a Guzzle
 * MockHandler; nothing reaches Zuma.
 */
class LaravelSurfaceTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [ZumaServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('zuma.base_url', 'https://zuma.test');
        $app['config']->set('zuma.username', 'merchant-a');
        $app['config']->set('zuma.password', 'not-a-secret');
        $app['config']->set('zuma.token_ttl', 120);
    }

    public function test_provider_merges_package_config(): void
    {
        // timeout and verify_ssl come only from the package config.
        $this->assertSame(30, (int) config('zuma.timeout'));
        $this->assertArrayHasKey('verify_ssl', config('zuma'));
    }

    public function test_singleton_and_facade_resolve_one_client(): void
    {
        $client = $this->app->make('zuma');

        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame($client, $this->app->make('zuma'));
        $this->assertSame($client, Zuma::getFacadeRoot());
    }

    public function test_login_token_is_cached_and_reused(): void
    {
        $history = [];
        $client = $this->clientWithResponses($history, [
            new Response(200, [], json_encode(['token' => 'jwt-1'])),
            new Response(200, [], json_encode(['ok' => true])),
        ]);

        $client->request('GET', '/commerce/ping');

        $this->assertCount(2, $history);
        $this->assertSame('/commerce/login', $history[0]['request']->getUri()->getPath());
        $this->assertSame('Bearer jwt-1', $history[1]['request']->getHeaderLine('Authorization'));
        $this->assertSame('jwt-1', Cache::get('zuma_token_'.md5('merchant-a')));

        // A new client for the same merchant starts from the cached token: no second login.
        $history2 = [];
        $second = $this->clientWithResponses($history2, [new Response(200, [], json_encode(['ok' => true]))]);
        $second->request('GET', '/commerce/ping');

        $this->assertCount(1, $history2);
        $this->assertSame('Bearer jwt-1', $history2[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_401_forgets_the_cached_token_and_logs_in_again(): void
    {
        Cache::put('zuma_token_'.md5('merchant-a'), 'stale', 120);

        $history = [];
        $client = $this->clientWithResponses($history, [
            new Response(401, [], json_encode(['message' => 'expired'])),
            new Response(200, [], json_encode(['token' => 'jwt-2'])),
            new Response(200, [], json_encode(['ok' => true])),
        ]);

        $client->request('GET', '/commerce/ping');

        $this->assertSame('Bearer stale', $history[0]['request']->getHeaderLine('Authorization'));
        $this->assertSame('/commerce/login', $history[1]['request']->getUri()->getPath());
        $this->assertSame('Bearer jwt-2', $history[2]['request']->getHeaderLine('Authorization'));
        $this->assertSame('jwt-2', Cache::get('zuma_token_'.md5('merchant-a')));
    }

    public function test_failed_relogin_after_401_leaves_no_token_cached(): void
    {
        $key = 'zuma_token_'.md5('merchant-a');
        Cache::put($key, 'stale', 120);

        $history = [];
        $client = $this->clientWithResponses($history, [
            new Response(401, [], json_encode(['message' => 'expired'])),
            new Response(500, [], json_encode(['message' => 'login down'])),
        ]);

        try {
            $client->request('GET', '/commerce/ping');
            $this->fail('expected the failed re-login to throw');
        } catch (\Exception $e) {
            $this->assertStringContainsString('Authentication failed', $e->getMessage());
        }

        $this->assertCount(2, $history);
        $this->assertFalse(Cache::has($key));
    }

    public function test_the_cached_token_expires_after_token_ttl(): void
    {
        $history = [];
        $client = $this->clientWithResponses($history, [
            new Response(200, [], json_encode(['token' => 'jwt-1'])),
            new Response(200, [], json_encode(['ok' => true])),
        ]);
        $client->request('GET', '/commerce/ping');
        $key = 'zuma_token_'.md5('merchant-a');

        $this->travel(119)->seconds();
        $this->assertSame('jwt-1', Cache::get($key));
        $this->travel(2)->seconds();
        $this->assertFalse(Cache::has($key), 'the token must not outlive zuma.token_ttl (120 s here)');
    }

    private function clientWithResponses(array &$history, array $responses): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        $client = new Client(config('zuma.base_url'), config('zuma.username'), config('zuma.password'));

        $property = (new \ReflectionClass(Client::class))->getProperty('httpClient');
        $property->setAccessible(true);
        $property->setValue($client, new GuzzleClient([
            'handler' => $stack,
            'base_uri' => config('zuma.base_url'),
            'http_errors' => true,
        ]));

        return $client;
    }
}
