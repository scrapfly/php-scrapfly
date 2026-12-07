<?php

declare(strict_types=1);

namespace Scrapfly\Tests;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Scrapfly\Crawler\CrawlerStatus;
use Scrapfly\CrawlerConfig;
use Scrapfly\CrawlerContentFormat;
use Scrapfly\Exception\ApiHttpClientException;
use Scrapfly\Exception\BadApiKeyException;
use Scrapfly\Exception\ConfigException;
use Scrapfly\Exception\ExtractionApiException;
use Scrapfly\Exception\ScrapeException;
use Scrapfly\Exception\ScreenshotApiException;
use Scrapfly\Exception\TooManyRequestsException;
use Scrapfly\Exception\TransportException;
use Scrapfly\Exception\UnblockerException;
use Scrapfly\Exception\UpstreamHttpClientException;
use Scrapfly\Exception\UpstreamHttpServerException;
use Scrapfly\ExtractionConfig;
use Scrapfly\ProxyPool;
use Scrapfly\ScheduleUpdate;
use Scrapfly\ScrapeConfig;
use Scrapfly\ScrapeResponse;
use Scrapfly\ScrapflyClient;
use Scrapfly\ScreenshotConfig;
use Scrapfly\ScreenshotFormat;

final class ScrapflyClientTest extends ClientTestCase
{
    public function testScrapeSendsTheConfigAndReadsTheResult(): void
    {
        $client = $this->client([self::json(self::scrapeEnvelope('<h1>Box</h1>'), headers: ['x-scrapfly-api-cost' => '6'])]);

        $response = $client->scrape(new ScrapeConfig(url: 'https://web-scraping.dev/products', proxyPool: ProxyPool::Unblocker, renderJs: true));

        $request = $this->sent[0]['request'];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('/scrape', $request->getUri()->getPath());
        self::assertSame(['key' => self::KEY, 'url' => 'https://web-scraping.dev/products', 'render_js' => 'true', 'proxy_pool' => 'unblocker'], $this->query());
        self::assertStringStartsWith('PHP Scrapfly SDK/', $request->getHeaderLine('user-agent'));
        self::assertSame('<h1>Box</h1>', $response->content());
        self::assertSame(200, $response->statusCode());
        self::assertSame(6, $response->cost());
        self::assertSame(160.0, $this->sent[0]['options']['timeout']);
    }

    public function testPostSendsTheEncodedBody(): void
    {
        $client = $this->client([self::json(self::scrapeEnvelope())]);

        $client->scrape(new ScrapeConfig(url: 'https://httpbin.dev/post', method: 'POST', data: ['q' => 'chocolate']));

        $request = $this->sent[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('q=chocolate', (string) $request->getBody());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('content-type'));
        self::assertSame('application/x-www-form-urlencoded', $this->query()['headers']['content-type']);
    }

    public function testAnUpstreamErrorStatusThrowsUnlessAsked(): void
    {
        $failed = self::scrapeEnvelope('not found', [
            'success' => false,
            'status_code' => 404,
            'error' => ['code' => 'ERR::SCRAPE::BAD_UPSTREAM_RESPONSE', 'message' => 'The target answered 404', 'retryable' => false],
        ]);

        try {
            $this->client([self::json($failed, 422)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev/404'));
            self::fail('no exception');
        } catch (UpstreamHttpClientException $exception) {
            self::assertSame('ERR::SCRAPE::BAD_UPSTREAM_RESPONSE', $exception->getErrorCode());
            self::assertSame(404, $exception->getHttpStatusCode());
            self::assertSame('SCRAPE', $exception->getResource());
        }

        $response = $this->client([self::json($failed, 422)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev/404', raiseOnUpstreamError: false));
        self::assertSame(404, $response->statusCode());
        self::assertSame('not found', $response->content());

        $failed['result']['status_code'] = 503;
        $this->expectException(UpstreamHttpServerException::class);
        $this->client([self::json($failed, 422)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev/503'));
    }

    public function testAScrapeErrorIsTheExceptionOfItsResource(): void
    {
        $blocked = self::scrapeEnvelope('', [
            'success' => false,
            'status_code' => 403,
            'error' => ['code' => 'ERR::ASP::SHIELD_PROTECTION_FAILED', 'message' => 'blocked', 'retryable' => true, 'doc_url' => 'https://scrapfly.io/docs/scrape-api/error/ERR::ASP::SHIELD_PROTECTION_FAILED'],
        ]);

        try {
            $this->client([self::json($blocked, 422, ['retry-after' => '30'])])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
            self::fail('no exception');
        } catch (UnblockerException $exception) {
            self::assertTrue($exception->isRetryable());
            self::assertSame(30, $exception->getRetryAfter());
            self::assertStringContainsString('SHIELD_PROTECTION_FAILED', (string) $exception->getDocumentationUrl());
        }

        $this->expectException(ScrapeException::class);
        $blocked['result']['error']['code'] = 'ERR::SCRAPE::DNS_NAME_NOT_RESOLVED';
        $this->client([self::json($blocked, 422)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testAnApiErrorEnvelopeIsTyped(): void
    {
        try {
            $this->client([self::json(['error_id' => 'e1', 'http_code' => 401, 'code' => 'ERR::AUTH::INVALID_KEY', 'message' => 'Invalid API key'], 401)])
                ->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
            self::fail('no exception');
        } catch (BadApiKeyException $exception) {
            self::assertSame('Invalid API key', $exception->getMessage());
        }

        $this->expectException(TooManyRequestsException::class);
        $this->client([self::json(['error_id' => 'e2', 'http_code' => 429, 'code' => 'ERR::SCRAPE::QUOTA_LIMIT_REACHED', 'message' => 'quota'], 429)])
            ->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testAConcurrencyRejectionCarriesItsCode(): void
    {
        // As the API answers it: `status: DONE`, a null `success`, the code in `error`.
        $rejected = [
            'config' => [], 'context' => [],
            'result' => ['status' => 'DONE', 'success' => null, 'status_code' => null, 'error' => [
                'code' => 'ERR::SCRAPE::TOO_MANY_CONCURRENT_REQUEST', 'http_code' => 429, 'retryable' => true,
                'message' => 'Account concurrency limit reached',
                'links' => ['Related Error Doc' => 'https://scrapfly.io/docs/scrape-api/error/ERR::SCRAPE::TOO_MANY_CONCURRENT_REQUEST'],
            ]],
        ];

        try {
            $this->client([self::json($rejected, 429)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
            self::fail('no exception');
        } catch (TooManyRequestsException $exception) {
            self::assertSame('ERR::SCRAPE::TOO_MANY_CONCURRENT_REQUEST', $exception->getErrorCode());
            self::assertSame(429, $exception->getHttpStatusCode());
            self::assertTrue($exception->isRetryable());
            self::assertStringEndsWith('TOO_MANY_CONCURRENT_REQUEST', (string) $exception->getDocumentationUrl());
        }
    }

    public function testABinaryDocumentIsDecoded(): void
    {
        $bytes = "RIFF\x00\x01\xffWEBP";
        $response = $this->client([self::json(self::scrapeEnvelope(base64_encode($bytes), ['format' => 'binary']))])
            ->scrape(new ScrapeConfig(url: 'https://web-scraping.dev/image.webp'));

        self::assertSame($bytes, $response->content());
        self::assertSame('binary', $response->format());
    }

    public function testALargeObjectIsFetchedInPlace(): void
    {
        $envelope = self::scrapeEnvelope('https://api.scrapfly.io/scrape/large-object/01J0?format=clob', ['format' => 'clob']);
        $client = $this->client([self::json($envelope), new Response(200, ['content-type' => 'text/plain'], str_repeat('a', 10))]);

        $response = $client->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));

        self::assertSame('aaaaaaaaaa', $response->content());
        self::assertSame('text', $response->format());
        self::assertSame('/scrape/large-object/01J0', $this->sent[1]['request']->getUri()->getPath());
        self::assertSame(['key' => self::KEY, 'format' => 'clob'], $this->query(1));
    }

    public function testALargeObjectOffTheApiHostIsRefused(): void
    {
        $envelope = self::scrapeEnvelope('https://httpbin.dev/blob/01J0', ['format' => 'blob']);

        try {
            $this->client([self::json($envelope)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
            self::fail('no exception');
        } catch (\Scrapfly\Exception\ScrapflyException $exception) {
            self::assertStringContainsString('not on the API host', $exception->getMessage());
        }
        self::assertCount(1, $this->sent, 'the key went to another host');
    }

    public function testHeadIsBuiltFromTheHeaders(): void
    {
        $response = $this->client([new Response(200, ['content-type' => 'text/html'])])
            ->scrape(new ScrapeConfig(url: 'https://web-scraping.dev', method: 'HEAD'));

        self::assertSame('HEAD', $this->sent[0]['request']->getMethod());
        self::assertTrue($response->isSuccess());
        self::assertSame('text/html', $response->responseHeaders()['content-type']);
        self::assertStringNotContainsString(self::KEY, json_encode($response->data, JSON_THROW_ON_ERROR));
    }

    public function testProxifiedReturnsTheTargetResponseAndThrowsARejection(): void
    {
        $response = $this->client([new Response(503, ['content-type' => 'text/html'], 'down')])
            ->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev'));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('true', $this->query()['proxified_response']);

        $this->expectException(UnblockerException::class);
        $this->client([new Response(422, ['x-scrapfly-reject-code' => 'ERR::ASP::SHIELD_PROTECTION_FAILED', 'x-scrapfly-reject-description' => 'blocked'])])
            ->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testAConnectionFailureIsRetriedAndNeverPrintsTheKey(): void
    {
        $request = new Request('GET', 'https://api.scrapfly.io/account?key=' . self::KEY);
        $refused = new ConnectException('cURL error 7: Failed to connect for https://api.scrapfly.io/account?key=' . self::KEY, $request, null, ['errno' => 7]);
        $client = $this->client([$refused, $refused, $refused]);

        try {
            $client->account();
            self::fail('no exception');
        } catch (TransportException $exception) {
            self::assertStringNotContainsString(self::KEY, $exception->getMessage());
            self::assertStringContainsString('key=REDACTED', $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertFalse($exception->isTimeout());
        }
        self::assertCount(3, $this->sent);
    }

    /** @return iterable<string, array{\Closure(ScrapflyClient): mixed, int}> */
    public static function callReplays(): iterable
    {
        yield 'session read, retried' => [static fn (ScrapflyClient $client): array => $client->cloudBrowserSession('s1'), 3];
        yield 'run info read, retried' => [static fn (ScrapflyClient $client): array => $client->cloudBrowserRunInfo('r1'), 3];
        // A stop that went through answers 404 when it is sent again.
        yield 'run stop, sent once' => [static fn (ScrapflyClient $client): array => $client->cloudBrowserRunStop('r1'), 1];
        yield 'session stop, sent once' => [static function (ScrapflyClient $client): void {
            $client->cloudBrowserSessionStop('s1');
        }, 1];
        yield 'crawl status read, retried' => [static fn (ScrapflyClient $client): CrawlerStatus => $client->crawlStatus('c1'), 3];
        yield 'crawl create, sent once' => [static fn (ScrapflyClient $client): array => $client->startCrawl(new CrawlerConfig(url: 'https://web-scraping.dev/products')), 1];
    }

    #[DataProvider('callReplays')]
    public function testACallIsSentAsOftenAsItsReplayAllows(\Closure $call, int $sends): void
    {
        $client = $this->apiAndBrowserClient(array_fill(0, 3, new ConnectException('reset', new Request('GET', '/'))));

        try {
            $call($client);
            self::fail('the call through a failed connection did not throw');
        } catch (TransportException) {
        }
        self::assertCount($sends, $this->sent);
    }

    public function testATimeoutIsNotRetried(): void
    {
        $request = new Request('GET', 'https://api.scrapfly.io/scrape');
        $timeout = new ConnectException('cURL error 28: Operation timed out', $request, null, ['errno' => 28]);
        $client = $this->client([$timeout, self::json(self::scrapeEnvelope())]);

        try {
            $client->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
            self::fail('no exception');
        } catch (TransportException $exception) {
            self::assertTrue($exception->isTimeout());
        }
        self::assertCount(1, $this->sent);
    }

    public function testARealConnectionErrorDoesNotPrintTheKey(): void
    {
        $client = new ScrapflyClient('scp-live-0123456789abcdef', 'http://127.0.0.1:1');

        try {
            $client->account();
            self::fail('no exception');
        } catch (TransportException $exception) {
            self::assertStringNotContainsString('0123456789abcdef', $exception->getMessage() . $exception->getTraceAsString());
        }
    }

    public function testTheKeyIsNotInTheTraceOrADump(): void
    {
        $key = 'scp-live-0123456789abcdef';
        $client = new ScrapflyClient($key, 'http://127.0.0.1:1');

        try {
            $client->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
            self::fail('no exception');
        } catch (TransportException $exception) {
            self::assertStringNotContainsString('0123456789abcdef', print_r(array_column($exception->getTrace(), 'args'), true));
        }
        try {
            (new ScrapeConfig(url: 'https://web-scraping.dev', extractionTemplate: 't', extractionEphemeralTemplate: ['a' => 1]))->toApiParams($key);
            self::fail('no exception');
        } catch (\Scrapfly\Exception\ScrapeConfigException $exception) {
            self::assertStringNotContainsString('0123456789abcdef', print_r(array_column($exception->getTrace(), 'args'), true));
        }

        self::assertStringNotContainsString('0123456789abcdef', print_r($client, true));
    }

    public function testARedirectIsReturnedNotFollowed(): void
    {
        $client = $this->client([new Response(302, ['location' => 'http://169.254.169.254/latest/meta-data/']), new Response(200, [], 'metadata')]);

        $response = $client->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev'));

        self::assertSame(302, $response->getStatusCode());
        self::assertCount(1, $this->sent);
    }

    public function testAProxifiedRejectionBeforeTheScrapeThrows(): void
    {
        $rejected = ['config' => [], 'context' => [], 'result' => ['status' => 'DONE', 'success' => null, 'error' => [
            'code' => 'ERR::SCRAPE::TOO_MANY_CONCURRENT_REQUEST', 'http_code' => 429, 'retryable' => true, 'message' => 'Account concurrency limit reached',
        ]]];

        $this->expectException(TooManyRequestsException::class);
        $this->client([self::json($rejected, 429)])->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testAWebhookJobIsReturnedNotThrown(): void
    {
        $queued = self::scrapeEnvelope('', ['status' => 'QUEUED', 'success' => null, 'error' => null]);
        $scrape = $this->client([self::json($queued)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev', webhook: 'my-hook'));
        self::assertSame('QUEUED', $scrape->result()['status']);

        $screenshot = $this->client([self::json(['success' => true, 'webhook_enqueued' => true, 'job_uuid' => 'j1'], 201)])
            ->screenshot(new ScreenshotConfig(url: 'https://web-scraping.dev', webhook: 'my-hook'));
        self::assertSame('j1', $screenshot->jobUuid);
        self::assertSame('', $screenshot->image);

        $extraction = $this->client([self::json(['success' => true, 'job_uuid' => 'j2'], 201)])
            ->extract(new ExtractionConfig(body: 'x', contentType: 'text/html', webhook: 'my-hook'));
        self::assertSame('j2', $extraction->jobUuid);
    }

    public function testAProxifiedRefusalWithANumericRejectCode(): void
    {
        $this->expectException(TooManyRequestsException::class);
        $this->client([new Response(429, ['x-scrapfly-reject-code' => '429', 'x-scrapfly-reject-description' => 'throttled', 'retry-after' => '10'])])
            ->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testAProxifiedBlockAfterTheTargetAnsweredThrows(): void
    {
        $blocked = self::scrapeEnvelope('', ['success' => false, 'status_code' => 403, 'error' => ['code' => 'ERR::ASP::SHIELD_PROTECTION_FAILED', 'message' => 'blocked']]);

        $this->expectException(UnblockerException::class);
        $this->client([self::json($blocked, 422, ['x-scrapfly-log' => '01J0'])])->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testAProxifiedTargetErrorIsKeptWhenAsked(): void
    {
        $response = $this->client([new Response(404, ['x-scrapfly-reject-code' => 'ERR::SCRAPE::BAD_UPSTREAM_RESPONSE', 'x-scrapfly-reject-http-code' => '404'], 'gone')])
            ->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev', raiseOnUpstreamError: false));
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('gone', (string) $response->getBody());
    }

    public function testAProxifiedTargetErrorIsAnUpstreamException(): void
    {
        // As the API sends it: the error's own code, 200, in Reject-Http-Code.
        $client = $this->client([new Response(503, [
            'x-scrapfly-reject-code' => 'ERR::SCRAPE::BAD_UPSTREAM_RESPONSE',
            'x-scrapfly-reject-description' => 'The target answered 503',
            'x-scrapfly-reject-http-code' => '200',
            'x-scrapfly-reject-retryable' => 'false',
        ], 'down')]);

        try {
            $client->scrapeProxified(new ScrapeConfig(url: 'https://web-scraping.dev'));
            self::fail('no exception');
        } catch (UpstreamHttpServerException $exception) {
            self::assertSame('ERR::SCRAPE::BAD_UPSTREAM_RESPONSE', $exception->getErrorCode());
            self::assertSame(503, $exception->getHttpStatusCode());
            self::assertFalse($exception->isRetryable());
        }
    }

    public function testAHeadFailureIsReadFromTheRejectHeaders(): void
    {
        $rejected = ['x-scrapfly-reject-code' => 'ERR::SCRAPE::BAD_UPSTREAM_RESPONSE', 'x-scrapfly-reject-http-code' => '404', 'x-scrapfly-log' => '01J0'];

        try {
            $this->client([new Response(404, $rejected)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev', method: 'HEAD'));
            self::fail('no exception');
        } catch (UpstreamHttpClientException $exception) {
            self::assertSame(404, $exception->getHttpStatusCode());
        }

        $response = $this->client([new Response(404, $rejected + ['content-type' => 'text/html'])])
            ->scrape(new ScrapeConfig(url: 'https://web-scraping.dev', method: 'HEAD', raiseOnUpstreamError: false));
        self::assertFalse($response->isSuccess());
        self::assertSame(['content-type' => 'text/html'], $response->responseHeaders());

        $this->expectException(BadApiKeyException::class);
        $this->client([new Response(401, ['x-scrapfly-reject-code' => 'ERR::AUTH::INVALID_KEY'])])
            ->scrape(new ScrapeConfig(url: 'https://web-scraping.dev', method: 'HEAD'));
    }

    public function testATargetStatusIsNotTakenForTheAccounts(): void
    {
        $blocked = self::scrapeEnvelope('', ['success' => false, 'status_code' => 429, 'error' => ['code' => 'ERR::ASP::SHIELD_PROTECTION_FAILED', 'message' => 'blocked']]);

        $this->expectException(UnblockerException::class);
        $this->client([self::json($blocked, 422)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testAFailedBinaryScrapeKeepsItsError(): void
    {
        $failed = self::scrapeEnvelope('', ['format' => 'binary', 'success' => false, 'status_code' => 404, 'error' => ['code' => 'ERR::SCRAPE::BAD_UPSTREAM_RESPONSE', 'message' => '404']]);

        $response = $this->client([self::json($failed, 422)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev/a.webp', raiseOnUpstreamError: false));
        self::assertSame('', $response->content());

        $this->expectException(UpstreamHttpClientException::class);
        $this->client([self::json($failed, 422)])->scrape(new ScrapeConfig(url: 'https://web-scraping.dev/a.webp'));
    }

    public function testAMissingLargeObjectIsAnError(): void
    {
        $envelope = self::scrapeEnvelope('https://api.scrapfly.io/scrape/large-object/01J0', ['format' => 'clob']);

        $this->expectException(ApiHttpClientException::class);
        $this->client([self::json($envelope), self::json(['error_id' => 'e', 'http_code' => 404, 'message' => 'expired'], 404)])
            ->scrape(new ScrapeConfig(url: 'https://web-scraping.dev'));
    }

    public function testVerifyIsLeftToTheClientUnlessSet(): void
    {
        $sent = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([self::json(['account' => []]), self::json(['account' => []])]));
        $stack->push(\GuzzleHttp\Middleware::history($sent));
        $http = new \GuzzleHttp\Client(['handler' => $stack, 'verify' => '/etc/ssl/corporate-ca.pem']);

        (new ScrapflyClient(self::KEY, httpClient: $http))->account();
        (new ScrapflyClient(self::KEY, httpClient: $http, verify: false))->account();

        self::assertSame('/etc/ssl/corporate-ca.pem', $sent[0]['options']['verify']);
        self::assertFalse($sent[1]['options']['verify']);
    }

    public function testConcurrentScrapeKeepsTheOrderAndReturnsFailures(): void
    {
        $blocked = self::scrapeEnvelope('', ['success' => false, 'error' => ['code' => 'ERR::ASP::SHIELD_PROTECTION_FAILED', 'message' => 'blocked']]);
        $client = $this->client([self::json(self::scrapeEnvelope('one')), self::json($blocked, 422), self::json(self::scrapeEnvelope('three'))]);

        $results = $client->concurrentScrape([
            new ScrapeConfig(url: 'https://web-scraping.dev/1'),
            new ScrapeConfig(url: 'https://web-scraping.dev/2'),
            new ScrapeConfig(url: 'https://web-scraping.dev/3'),
        ], concurrency: 1);

        self::assertInstanceOf(ScrapeResponse::class, $results[0]);
        self::assertSame('one', $results[0]->content());
        self::assertInstanceOf(UnblockerException::class, $results[1]);
        self::assertInstanceOf(ScrapeResponse::class, $results[2]);
        self::assertSame('three', $results[2]->content());

        $results = $this->client([self::json(self::scrapeEnvelope('ok'))])->concurrentScrape([
            new ScrapeConfig(url: 'https://web-scraping.dev/1', extractionTemplate: 't', extractionEphemeralTemplate: ['a' => 1]),
            new ScrapeConfig(url: 'https://web-scraping.dev/2'),
        ], concurrency: 2);
        self::assertInstanceOf(\Scrapfly\Exception\ScrapeConfigException::class, $results[0]);
        self::assertSame('ok', $results[1]->content());
    }

    public function testScreenshotReturnsTheImage(): void
    {
        $client = $this->client([new Response(200, ['content-type' => 'image/png', 'x-scrapfly-upstream-http-code' => '200', 'x-scrapfly-upstream-url' => 'https://web-scraping.dev/'], "\x89PNG")]);

        $screenshot = $client->screenshot(new ScreenshotConfig(url: 'https://web-scraping.dev', format: ScreenshotFormat::Png, capture: 'fullpage', proxyPool: ProxyPool::Basic));

        self::assertSame("\x89PNG", $screenshot->image);
        self::assertSame('png', $screenshot->extension());
        self::assertSame(200, $screenshot->upstreamStatusCode);
        self::assertSame(['key' => self::KEY, 'url' => 'https://web-scraping.dev', 'format' => 'png', 'capture' => 'fullpage', 'proxy_pool' => 'basic'], $this->query());

        $this->expectException(ScreenshotApiException::class);
        $this->client([self::json(['error_id' => 'e', 'http_code' => 422, 'code' => 'ERR::SCREENSHOT::INVALID', 'message' => 'bad'], 422)])
            ->screenshot(new ScreenshotConfig(url: 'https://web-scraping.dev'));
    }

    public function testExtractPostsTheDocument(): void
    {
        $client = $this->client([self::json(['data' => ['name' => 'Box'], 'content_type' => 'application/json'])]);

        $result = $client->extract(new ExtractionConfig(body: '<h1>Box</h1>', contentType: 'text/html', url: 'https://web-scraping.dev/p/1', extractionPrompt: 'product name'));

        $request = $this->sent[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('<h1>Box</h1>', (string) $request->getBody());
        self::assertSame('text/html', $request->getHeaderLine('content-type'));
        self::assertFalse($request->hasHeader('content-encoding'));
        self::assertSame(['name' => 'Box'], $result->data);

        $this->expectException(ExtractionApiException::class);
        $this->client([self::json(['error_id' => 'e', 'http_code' => 422, 'code' => 'ERR::EXTRACTION::INVALID', 'message' => 'bad'], 422)])
            ->extract(new ExtractionConfig(body: 'x', contentType: 'text/html'));
    }

    public function testVerifyApiKey(): void
    {
        self::assertTrue($this->client([self::json(['account' => []])])->verifyApiKey());
        self::assertFalse($this->client([self::json(['error_id' => 'e', 'http_code' => 401], 401)])->verifyApiKey());

        $this->expectException(ApiHttpClientException::class);
        $this->client([self::json(['error_id' => 'e', 'http_code' => 403, 'message' => 'suspended'], 403)])->account();
    }

    /**
     * Every call that puts an id into its path, its other arguments valid, with an id of "", "." or "..": a call of two
     * ids has a row for each.
     *
     * @return iterable<string, array{\Closure(ScrapflyClient, string): mixed, string}>
     */
    public static function callsOfAnEmptyOrDotSegmentId(): iterable
    {
        $calls = [
            'cloudBrowserSessionStop' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserSessionStop($id),
            'cloudBrowserSession' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserSession($id),
            'cloudBrowserRunInfo' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserRunInfo($id),
            'cloudBrowserRunStop' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserRunStop($id),
            'cloudBrowserPlayback' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserPlayback($id),
            'cloudBrowserVideo' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVideo($id),
            'cloudBrowserExtensionGet' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserExtensionGet($id),
            'cloudBrowserExtensionDelete' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserExtensionDelete($id),
            'cloudBrowserVaultGet' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultGet($id),
            'cloudBrowserVaultUpdate' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultUpdate($id, name: 'logins'),
            'cloudBrowserVaultDelete' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultDelete($id),
            'cloudBrowserVaultRotate' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultRotate($id, 'vault-key'),
            'cloudBrowserVaultItemList' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultItemList($id),
            'cloudBrowserVaultItemCreate' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultItemCreate($id, 'vault-key', 'password', 'web-scraping.dev', 'https://web-scraping.dev', ['password' => 'hunter2']),
            'cloudBrowserVaultItemUpdate, its vault id' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultItemUpdate($id, 'item-1', label: 'web-scraping.dev'),
            'cloudBrowserVaultItemUpdate, its item id' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultItemUpdate('vault-1', $id, label: 'web-scraping.dev'),
            'cloudBrowserVaultItemDelete, its vault id' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultItemDelete($id, 'item-1'),
            'cloudBrowserVaultItemDelete, its item id' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultItemDelete('vault-1', $id),
            'cloudBrowserVaultServiceLink' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultServiceLink($id, 'vault-key', 'service-token', ['vault_name' => 'Shared']),
            'cloudBrowserVaultServiceUpdate' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultServiceUpdate($id),
            'cloudBrowserVaultServiceUnlink' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultServiceUnlink($id),
            'cloudBrowserVaultServiceSync' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultServiceSync($id, 'vault-key'),
            'cloudBrowserVaultServiceTest' => static fn (ScrapflyClient $client, string $id): mixed => $client->cloudBrowserVaultServiceTest($id, 'vault-key'),
            'crawlStatus' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlStatus($id),
            'crawlUrls' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlUrls($id),
            'crawlContents' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlContents($id, CrawlerContentFormat::Markdown),
            'crawlContent' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlContent($id, 'https://web-scraping.dev/products'),
            'crawlArtifact' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlArtifact($id),
            'crawlCancel' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlCancel($id),
            'crawlRefreshNow' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlRefreshNow($id),
            'crawlRefreshSettings' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlRefreshSettings($id, enabled: true),
            'crawlRefreshHistory' => static fn (ScrapflyClient $client, string $id): mixed => $client->crawlRefreshHistory($id),
            'getSchedule' => static fn (ScrapflyClient $client, string $id): mixed => $client->getSchedule($id),
            'updateSchedule' => static fn (ScrapflyClient $client, string $id): mixed => $client->updateSchedule($id, new ScheduleUpdate(notes: 'weekly')),
            'cancelSchedule' => static fn (ScrapflyClient $client, string $id): mixed => $client->cancelSchedule($id),
            'pauseSchedule' => static fn (ScrapflyClient $client, string $id): mixed => $client->pauseSchedule($id),
            'resumeSchedule' => static fn (ScrapflyClient $client, string $id): mixed => $client->resumeSchedule($id),
            'executeSchedule' => static fn (ScrapflyClient $client, string $id): mixed => $client->executeSchedule($id),
        ];
        foreach ($calls as $name => $call) {
            foreach (['', '.', '..'] as $id) {
                yield "{$name}, id \"{$id}\"" => [$call, $id];
            }
        }
    }

    #[DataProvider('callsOfAnEmptyOrDotSegmentId')]
    public function testAnEmptyOrDotSegmentIdIsRefusedBeforeAnyRequest(\Closure $call, string $id): void
    {
        $client = $this->client([self::json([])]);

        try {
            $call($client, $id);
            self::fail('the call of an empty or dot segment id did not throw');
        } catch (ConfigException $exception) {
            self::assertSame('An id must not be empty, "." or "..": got "' . $id . '"', $exception->getMessage());
        }
        self::assertCount(0, $this->sent);
    }
}
