<?php

declare(strict_types=1);

namespace Scrapfly\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Scrapfly\BrowserConfig;
use Scrapfly\Exception\CloudBrowserException;
use Scrapfly\Exception\ConfigException;
use Scrapfly\Exception\ScrapflyException;
use Scrapfly\Exception\TransportException;
use Scrapfly\NetworkPolicy;
use Scrapfly\ScrapflyClient;
use Scrapfly\UnblockConfig;

final class CloudBrowserTest extends ClientTestCase
{
    public function testTheUrlCarriesTheKeyAndEveryOptionSet(): void
    {
        $url = $this->browserClient([])->cloudBrowserUrl(new BrowserConfig(
            proxyPool: 'residential',
            os: 'linux',
            country: 'us',
            languages: ['en-US', ' fr ', ''],
            session: 'shared-shop',
            autoClose: false,
            timeout: 600,
            extensions: ['ext1', 'ext2'],
            blockImages: true,
            targetUrl: 'https://web-scraping.dev/products?page=2',
            vault: 'v1',
            vaultKey: 'k+/=',
            hitlAllowedNetworks: ['10.0.0.0/8'],
            shareCdp: true,
        ));

        self::assertStringStartsWith('wss://browser.web-scraping.dev?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame([
            'api_key' => self::KEY,
            'proxy_pool' => 'residential',
            'os' => 'linux',
            'session' => 'shared-shop',
            'country' => 'us',
            'languages' => 'en-US,fr',
            'timeout' => '600',
            'extensions' => 'ext1,ext2',
            'target_url' => 'https://web-scraping.dev/products?page=2',
            'vault' => 'v1',
            'vault_key' => 'k+/=',
            'hitl_allowed_networks' => '10.0.0.0/8',
            'auto_close' => 'false',
            'share_cdp' => 'true',
            'block_images' => 'true',
        ], $query);
    }

    public function testNetworkPolicyReachesTheWebSocketQuery(): void
    {
        $client = $this->browserClient([]);
        foreach ([
            [NetworkPolicy::block('httpbin.dev'), ['block' => ['httpbin.dev']]],
            [NetworkPolicy::allow('web-scraping.dev', '192.0.2.7'), ['allow' => ['web-scraping.dev', '192.0.2.7']]],
            [new NetworkPolicy(allow: ['web-scraping.dev'], block: ['ads.web-scraping.dev']), ['allow' => ['web-scraping.dev'], 'block' => ['ads.web-scraping.dev']]],
        ] as [$policy, $expected]) {
            $url = $client->cloudBrowserUrl(new BrowserConfig(networkPolicy: $policy));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            self::assertSame($expected, json_decode($query['network_policy'], true, flags: JSON_THROW_ON_ERROR));
        }
    }

    public function testTheDefaultUrlCarriesTheKeyAlone(): void
    {
        $client = new ScrapflyClient(self::KEY);

        $url = 'wss://browser.scrapfly.io?api_key=' . self::KEY;
        self::assertSame($url, $client->cloudBrowserUrl());
        self::assertSame($url, $client->cloudBrowserUrl(new BrowserConfig(networkPolicy: new NetworkPolicy())));
    }

    public function testVncPasswordIsSaltedWithTheKey(): void
    {
        $client = $this->browserClient([]);

        self::assertSame(substr(hash('sha256', self::KEY), 0, 8), $client->cloudBrowserProjectSalt());
        self::assertSame($client->cloudBrowserProjectSalt() . '-s3cret', $client->cloudBrowserVncPassword(new BrowserConfig(enableVnc: true, vncPassword: 's3cret')));

        $this->expectException(ConfigException::class);
        $client->cloudBrowserVncPassword(new BrowserConfig(vncPassword: 's3cret'));
    }

    public function testATimeoutPastTheCeilingIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        new BrowserConfig(timeout: BrowserConfig::MAX_TIMEOUT + 1);
    }

    public function testSecretsAreMaskedInDumps(): void
    {
        $dump = print_r(new BrowserConfig(vaultKey: 'vk-secret', vncPassword: 'vnc-secret', byopProxy: 'socks5h://u:p@h:1'), true);

        self::assertStringNotContainsString('secret', $dump);
        self::assertStringNotContainsString('u:p@', $dump);
    }

    public function testUnblockPostsToTheBrowserHostOnce(): void
    {
        $client = $this->browserClient([
            self::json(['ws_url' => 'wss://browser.web-scraping.dev/cdp/1', 'session_id' => 's1', 'run_id' => 'r1']),
            new \GuzzleHttp\Exception\ConnectException('reset', new \GuzzleHttp\Psr7\Request('POST', '/')),
        ]);

        $result = $client->cloudBrowserUnblock(new UnblockConfig(url: 'https://web-scraping.dev/products', country: 'us', session: 'shop', enableMcp: true));

        self::assertSame('s1', $result['session_id']);
        $request = $this->sent[0]['request'];
        self::assertSame('https://browser.web-scraping.dev/unblock', (string) $request->getUri()->withQuery(''));
        self::assertSame(self::KEY, $this->query()['key']);
        self::assertSame(['url' => 'https://web-scraping.dev/products', 'country' => 'us', 'session' => 'shop', 'enable_mcp' => true], $this->jsonBody());

        // The Unblocker navigation is billed: a failed connection is not retried.
        try {
            $client->cloudBrowserUnblock(new UnblockConfig(url: 'https://web-scraping.dev/products'));
            self::fail('the failed unblock did not throw');
        } catch (\Scrapfly\Exception\TransportException) {
        }
        self::assertCount(2, $this->sent);
        self::assertSame(160.0, $this->sent[0]['options']['timeout'], 'the default navigation fits the read timeout');
    }

    public function testALongUnblockNavigationIsWaitedFor(): void
    {
        $client = $this->browserClient([self::json(['ws_url' => 'wss://browser.web-scraping.dev/cdp/1', 'session_id' => 's1', 'run_id' => 'r1'])]);

        $client->cloudBrowserUnblock(new UnblockConfig(url: 'https://web-scraping.dev/products', timeout: 240));

        self::assertSame(300, $this->sent[0]['options']['timeout']);
    }

    public function testAVaultIsCreatedOnce(): void
    {
        // Its key is in this answer only: a second vault would leave the first one's lost.
        $client = $this->browserClient([new \GuzzleHttp\Exception\ConnectException('empty reply', new \GuzzleHttp\Psr7\Request('POST', '/'))]);

        try {
            $client->cloudBrowserVaultCreate('shop');
            self::fail('the failed create did not throw');
        } catch (\Scrapfly\Exception\TransportException) {
        }
        self::assertCount(1, $this->sent);
    }

    public function testBrowserErrorsAreTyped(): void
    {
        $client = $this->browserClient([self::json(['code' => 'ERR::BROWSER::SESSION_NOT_FOUND', 'message' => 'no such session', 'http_code' => 404], 404)]);

        try {
            $client->cloudBrowserSessionStop('nope');
            self::fail('the stop of an unknown session did not throw');
        } catch (CloudBrowserException $e) {
            self::assertSame('ERR::BROWSER::SESSION_NOT_FOUND', $e->getErrorCode());
            self::assertSame(404, $e->getHttpStatusCode());
        }
    }

    /**
     * The ids hold a space, a slash and a question mark, which the path must escape.
     *
     * @return iterable<string, array{\Closure(ScrapflyClient): array<string, mixed>, string, string, array<string, mixed>}>
     */
    public static function cloudBrowserCalls(): iterable
    {
        yield 'session' => [
            static fn (ScrapflyClient $client): array => $client->cloudBrowserSession('checkout flow/1'),
            'GET',
            '/session/checkout%20flow%2F1',
            [
                'session_id' => 'checkout flow/1',
                'run_id' => 'run-1',
                'proxy_pool' => 'datacenter',
                'start_time' => '2026-12-06T10:00:00Z',
                'runtime_ms' => 4200,
                'timeout' => 900,
                'attached_by' => 'playwright',
                'attached_at' => '2026-12-06T10:00:01Z',
                'env' => 'LIVE',
                'project' => 'default',
                'annotations' => ['team' => 'growth'],
                'stop_url' => '/run/run-1/stop',
                'mcp_endpoint' => '/mcp/run-1',
                'vnc_enabled' => true,
                'rtc_enabled' => true,
                'vnc_password' => '1a2b3c4d-vnc-secret',
                'rtc_username' => 'rtc-user',
                'rtc_password' => 'rtc-secret',
                'bandwidth_up' => 10,
                'bandwidth_down' => 20,
            ],
        ];
        yield 'run info' => [
            static fn (ScrapflyClient $client): array => $client->cloudBrowserRunInfo('run/1?x'),
            'GET',
            '/run/run%2F1%3Fx/info',
            [
                'run_id' => 'run/1?x',
                'state' => 'finished',
                'start_time' => '2026-12-06T10:00:00Z',
                'end_time' => '2026-12-06T10:00:31Z',
                'runtime_ms' => 31000,
                'bandwidth_up' => 1,
                'bandwidth_down' => 2,
                'proxy_pool' => 'residential',
                'session_id' => 'checkout flow/1',
                'success' => true,
                'api_credits' => 12,
                'navigated_urls' => ['https://web-scraping.dev/products'],
                'first_url' => 'https://web-scraping.dev/products',
            ],
        ];
        yield 'run stop' => [
            static fn (ScrapflyClient $client): array => $client->cloudBrowserRunStop('run/1?x'),
            'POST',
            '/run/run%2F1%3Fx/stop',
            ['success' => true, 'run_id' => 'run/1?x', 'session_id' => 'checkout flow/1', 'message' => 'Session terminated successfully'],
        ];
    }

    /** @param array<string, mixed> $answer */
    #[DataProvider('cloudBrowserCalls')]
    public function testACloudBrowserCallSendsItsMethodToThePathOfItsId(\Closure $call, string $method, string $path, array $answer): void
    {
        $client = $this->browserClient([self::json($answer)]);

        $got = $call($client);

        self::assertSame($answer, $got);
        self::assertCount(1, $this->sent);
        $request = $this->sent[0]['request'];
        self::assertSame($method, $request->getMethod());
        self::assertSame('https://browser.web-scraping.dev' . $path, (string) $request->getUri()->withQuery(''));
        self::assertSame(['key' => self::KEY], $this->query());
    }

    /**
     * Each route's 404 answer, and the message the exception carries.
     *
     * @return iterable<string, array{\Closure(ScrapflyClient): array<string, mixed>, array<string, string>, string}>
     */
    public static function cloudBrowserCallsOfAnUnknownId(): iterable
    {
        yield 'session' => [
            static fn (ScrapflyClient $client): array => $client->cloudBrowserSession('s1'),
            ['error' => 'Session not found or expired'],
            'Session not found or expired',
        ];
        yield 'run info' => [
            static fn (ScrapflyClient $client): array => $client->cloudBrowserRunInfo('r1'),
            ['error' => 'run not found', 'message' => 'The run may still be processing. Try again in a few seconds.'],
            'The run may still be processing. Try again in a few seconds.',
        ];
        yield 'run stop' => [
            static fn (ScrapflyClient $client): array => $client->cloudBrowserRunStop('r1'),
            ['error' => 'Session not found or already stopped'],
            'Session not found or already stopped',
        ];
    }

    /** @param array<string, string> $answer */
    #[DataProvider('cloudBrowserCallsOfAnUnknownId')]
    public function testACloudBrowserCallOfAnUnknownIdThrowsItsNotFound(\Closure $call, array $answer, string $message): void
    {
        $client = $this->browserClient([self::json($answer, 404)]);

        try {
            $call($client);
            self::fail('the call of an unknown id did not throw');
        } catch (CloudBrowserException $exception) {
            self::assertSame(404, $exception->getHttpStatusCode());
            self::assertSame($message, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{\Closure(ScrapflyClient): mixed, int}> */
    public static function cloudBrowserCallReplays(): iterable
    {
        yield 'session read, retried' => [static fn (ScrapflyClient $client): array => $client->cloudBrowserSession('s1'), 3];
        yield 'run info read, retried' => [static fn (ScrapflyClient $client): array => $client->cloudBrowserRunInfo('r1'), 3];
        // A stop that went through answers 404 when it is sent again.
        yield 'run stop, sent once' => [static fn (ScrapflyClient $client): array => $client->cloudBrowserRunStop('r1'), 1];
        yield 'session stop, sent once' => [static function (ScrapflyClient $client): void {
            $client->cloudBrowserSessionStop('s1');
        }, 1];
    }

    #[DataProvider('cloudBrowserCallReplays')]
    public function testACloudBrowserCallIsSentAsOftenAsItsReplayAllows(\Closure $call, int $sends): void
    {
        $client = $this->browserClient(array_fill(0, 3, new ConnectException('reset', new Request('GET', '/'))));

        try {
            $call($client);
            self::fail('the call through a failed connection did not throw');
        } catch (TransportException) {
        }
        self::assertCount($sends, $this->sent);
    }

    /** @return iterable<string, array{string, string}> */
    public static function successesThatAreNotAJsonObject(): iterable
    {
        yield 'an HTML page' => ['<html><body>Bad gateway</body></html>', 'The API answered a body that is not JSON: Syntax error'];
        yield 'an empty body' => ['', 'The API answered a body that is not JSON: Syntax error'];
        yield 'a JSON string' => ['"ok"', 'The API answered a JSON string, not an object'];
        yield 'JSON null' => ['null', 'The API answered a JSON null, not an object'];
        yield 'a JSON number' => ['1', 'The API answered a JSON number, not an object'];
    }

    #[DataProvider('successesThatAreNotAJsonObject')]
    public function testACloudBrowserSuccessThatIsNotAJsonObjectThrows(string $body, string $message): void
    {
        $client = $this->browserClient([new Response(200, ['content-type' => 'text/html'], $body)]);

        try {
            $client->cloudBrowserSessions();
            self::fail('a 200 that is not a JSON object read as the answer');
        } catch (ScrapflyException $exception) {
            self::assertSame(200, $exception->getHttpStatusCode());
            self::assertSame($message, $exception->getMessage());
        }
    }

    /** @return iterable<string, array{string, array<mixed>}> */
    public static function successesThatAreTheAnswer(): iterable
    {
        yield 'an empty object' => ['{}', []];
        yield 'a list' => ['[{"session_id":"s1"}]', [['session_id' => 's1']]];
    }

    /** @param array<mixed> $answer */
    #[DataProvider('successesThatAreTheAnswer')]
    public function testACloudBrowserSuccessThatIsAJsonObjectOrListIsTheAnswer(string $body, array $answer): void
    {
        $client = $this->browserClient([new Response(200, ['content-type' => 'application/json'], $body)]);

        self::assertSame($answer, $client->cloudBrowserSessions());
    }

    public function testACloudBrowserErrorThatIsNotJsonThrowsItsBody(): void
    {
        $client = $this->browserClient([new Response(403, ['content-type' => 'text/html'], '<html>Forbidden</html>')]);

        try {
            $client->cloudBrowserSessions();
            self::fail('a 403 did not throw');
        } catch (CloudBrowserException $exception) {
            self::assertSame(403, $exception->getHttpStatusCode());
            self::assertSame('<html>Forbidden</html>', $exception->getMessage());
        }
    }

    public function testVaultCallsSendTheKeyAsAHeaderOnly(): void
    {
        $client = $this->browserClient(array_fill(0, 5, self::json(['ok' => true])));

        $client->cloudBrowserVaultItemCreate('v1', 'vault-key', 'password', 'Shop', 'https://web-scraping.dev', ['password' => 'p'], username: 'user');
        self::assertSame('vault-key', $this->sent[0]['request']->getHeaderLine('x-vault-key'));
        self::assertArrayNotHasKey('vault_key', $this->query(0));
        self::assertSame(['type' => 'password', 'label' => 'Shop', 'origin' => 'https://web-scraping.dev', 'secret' => ['password' => 'p'], 'username' => 'user'], $this->jsonBody(0));

        $client->cloudBrowserVaultItemUpdate('v1', 'i1', label: 'Shop 2');
        self::assertSame('PATCH', $this->sent[1]['request']->getMethod());
        self::assertFalse($this->sent[1]['request']->hasHeader('x-vault-key'));
        self::assertSame(['label' => 'Shop 2'], $this->jsonBody(1));

        $client->cloudBrowserVaultServiceLink('v1', 'vault-key', 'ops_token', ['vault_id' => 'up1', 'token_item_id' => 'set-by-server']);
        self::assertSame(['linked_service' => '1password', 'token' => 'ops_token', 'linked_service_data' => ['vault_id' => 'up1']], $this->jsonBody(2));

        $client->cloudBrowserVaultServiceTest('v1', 'vault-key');
        self::assertSame('', (string) $this->sent[3]['request']->getBody(), 'a probe of the sealed token sends no body');

        $client->cloudBrowserVaultServiceUnlink('v1', keepItems: false);
        self::assertSame('false', $this->query(4)['keep_items']);
        self::assertSame('DELETE', $this->sent[4]['request']->getMethod());
    }

    public function testANewSecretNeedsTheKeyAndItsType(): void
    {
        $this->expectException(ConfigException::class);
        $this->browserClient([])->cloudBrowserVaultItemUpdate('v1', 'i1', secret: ['password' => 'p'], type: 'password');
    }

    public function testWaitForPlaybackPollsWhileUploading(): void
    {
        $client = $this->browserClient([
            self::json(['status' => 'uploading', 'retry_after_ms' => 1]),
            self::json(['status' => 'ready', 'video_url' => 'https://x/video']),
        ]);

        self::assertSame('ready', $client->cloudBrowserWaitForPlayback('r1')['status']);
        self::assertCount(2, $this->sent);
    }

    public function testExtensionUploadIsAMultipartFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ext') . '.zip';
        file_put_contents($path, 'PK-zip-bytes');
        $client = $this->browserClient([self::json(['extension' => ['id' => 'e1'], 'is_update' => false])]);

        try {
            self::assertSame('e1', $client->cloudBrowserExtensionUpload($path)['extension']['id']);
        } finally {
            unlink($path);
        }
        $body = (string) $this->sent[0]['request']->getBody();
        self::assertStringContainsString('name="file"; filename="' . basename($path) . '"', $body);
        self::assertStringContainsString('PK-zip-bytes', $body);
    }

    /** @param list<mixed> $replies */
    private function browserClient(array $replies): ScrapflyClient
    {
        $this->sent = [];
        $stack = HandlerStack::create(new MockHandler($replies));
        $stack->push(Middleware::history($this->sent));

        return new ScrapflyClient(self::KEY, 'https://api.web-scraping.dev', new Client(['handler' => $stack]), cloudBrowserHost: 'wss://browser.web-scraping.dev/');
    }
}
