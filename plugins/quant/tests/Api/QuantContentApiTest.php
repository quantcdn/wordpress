<?php

declare(strict_types=1);

namespace Quant\Tests\Api;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Quant\Api\ApiResponse;
use Quant\Api\QuantContentApi;
use Quant\Api\RetryPolicy;
use Quant\Api\TransportError;
use Quant\Tests\Support\FakeHttpClient;
use Quant\Tests\Support\WordPressStubs;

#[CoversClass(QuantContentApi::class)]
#[CoversClass(ApiResponse::class)]
final class QuantContentApiTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use WordPressStubs;

    private FakeHttpClient $http;
    private QuantContentApi $api;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->stubCommonWordPressFunctions();

        $this->http = new FakeHttpClient();
        $this->api = new QuantContentApi($this->mockSettings(credentials: [
            'organization' => 'acme',
            'project' => 'site',
            'token' => 'secret',
            'endpoint' => 'https://api.quantcdn.io/',
        ]), $this->http, RetryPolicy::none());

        $this->file = tempnam(sys_get_temp_dir(), 'quant');
        file_put_contents($this->file, 'hello');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Monkey\tearDown();
        parent::tearDown();
    }

    #[Test]
    public function it_pings_with_the_project_headers(): void
    {
        $this->http->respondOk(['project' => ['name' => 'site'], 'config' => ['search_enabled' => true]]);

        $response = $this->api->ping();

        $this->assertTrue($response->success);
        $this->assertSame('GET', $this->http->last()['method']);
        $this->assertSame('https://api.quantcdn.io/v1/ping', $this->http->last()['url']);
        $this->assertSame(['Quant-Token' => 'secret', 'Quant-Project' => 'site', 'Quant-Customer' => 'acme'], $this->http->last()['headers']);
        $this->assertTrue($response->data['config']['search_enabled']);
    }

    #[Test]
    public function it_publishes_markup_to_the_v1_root_with_filtered_info(): void
    {
        $this->http->respondOk(['url' => '/about', 'attachments' => []]);

        $response = $this->api->publish('/about/', '<html/>', [
            'author_name' => str_repeat('a', 200),
            'source' => 'wordpress',
            'log' => 'changed',
            'post_type' => 'page',
            'title' => '',
        ], [
            'content_timestamp' => 1700000000,
            'search_record' => ['title' => 'About'],
            'proxy_override' => true,
            'headers' => ['content_type' => 'application/xml'],
        ]);

        $call = $this->http->last();
        $this->assertTrue($response->success);
        $this->assertSame('POST', $call['method']);
        $this->assertSame('https://api.quantcdn.io/v1', $call['url']);
        $this->assertSame('/about', $call['body']['url']);
        $this->assertSame('<html/>', $call['body']['content']);
        $this->assertTrue($call['body']['published']);
        $this->assertTrue($call['body']['find_attachments']);
        $this->assertSame(1700000000, $call['body']['content_timestamp']);
        $this->assertSame(['title' => 'About'], $call['body']['search_record']);
        $this->assertTrue($call['body']['proxy_override']);
        $this->assertSame(['content_type' => 'application/xml'], $call['body']['headers']);
        $this->assertSame(['author_name', 'log', 'source'], array_keys($call['body']['info']));
        $this->assertSame(128, strlen($call['body']['info']['author_name']));
    }

    #[Test]
    public function it_omits_info_when_nothing_valid_remains(): void
    {
        $this->http->respondOk();

        $this->api->publish('/x', 'y', ['post_type' => 'page']);

        $this->assertArrayNotHasKey('info', $this->http->last()['body']);
    }

    #[Test]
    public function it_unpublishes_with_a_patch_and_the_quant_url_header(): void
    {
        $this->http->respondOk(['published' => false]);

        $response = $this->api->unpublish('/blog/post/');

        $this->assertTrue($response->success);
        $this->assertSame('PATCH', $this->http->last()['method']);
        $this->assertSame('https://api.quantcdn.io/v1/unpublish', $this->http->last()['url']);
        $this->assertSame('/blog/post', $this->http->last()['headers']['Quant-Url']);
    }

    #[Test]
    public function it_treats_already_unpublished_content_as_success(): void
    {
        $this->http->respondWith(['code' => 404, 'body' => json_encode(['error' => true, 'errorMsg' => 'Resource is already unpublished'])]);

        $response = $this->api->unpublish('/gone');

        $this->assertTrue($response->success);
        $this->assertSame('Already unpublished', $response->message);
    }

    #[Test]
    public function it_uploads_files_as_multipart_with_the_file_url_header(): void
    {
        $this->http->respondOk(['md5' => 'abc']);

        $response = $this->api->uploadFile('/wp-content/uploads/a.txt/', $this->file);

        $call = $this->http->last();
        $this->assertTrue($response->success);
        $this->assertSame('UPLOAD', $call['method']);
        $this->assertSame('https://api.quantcdn.io/v1', $call['url']);
        $this->assertSame('/wp-content/uploads/a.txt', $call['headers']['Quant-File-Url']);
        $this->assertSame($this->file, $call['body']['file']);
        $this->assertSame('data', $call['body']['field']);
    }

    #[Test]
    public function it_treats_an_unchanged_file_as_success(): void
    {
        $this->http->respondWith(['code' => 400, 'body' => json_encode(['error' => true, 'errorMsg' => 'MD5 already matches existing file.'])]);

        $this->assertTrue($this->api->uploadFile('/a.txt', $this->file)->success);
    }

    #[Test]
    public function it_fails_an_upload_for_a_missing_file(): void
    {
        $response = $this->api->uploadFile('/a.txt', '/nope/missing.txt');

        $this->assertFalse($response->success);
        $this->assertSame([], $this->http->calls);
    }

    #[Test]
    public function it_uploads_generated_contents_as_a_named_file(): void
    {
        $this->http->respondOk(['url' => '/wp-sitemap.xml']);

        $response = $this->api->uploadContents('/wp-sitemap.xml/', '<urlset/>');

        $this->assertTrue($response->success);
        $call = $this->http->last();
        $this->assertSame('UPLOAD_CONTENTS', $call['method']);
        $this->assertSame('https://api.quantcdn.io/v1', $call['url']);
        $this->assertSame('/wp-sitemap.xml', $call['headers']['Quant-File-Url']);
        $this->assertSame(['contents' => '<urlset/>', 'filename' => 'wp-sitemap.xml', 'field' => 'data'], $call['body']);
    }

    #[Test]
    public function it_creates_redirects(): void
    {
        $this->http->respondOk();

        $this->api->createRedirect('old-page/', 'https://other.com/landing', 302);

        $call = $this->http->last();
        $this->assertSame('https://api.quantcdn.io/v1/redirect', $call['url']);
        $this->assertSame([
            'url' => '/old-page',
            'redirect_url' => 'https://other.com/landing',
            'redirect_http_code' => 302,
            'published' => true,
        ], $call['body']);
    }

    #[Test]
    public function it_defaults_odd_redirect_codes_to_301_and_refuses_self_redirects(): void
    {
        $this->http->respondOk();
        $this->api->createRedirect('/a', '/b/', 418);
        $this->assertSame(301, $this->http->last()['body']['redirect_http_code']);
        $this->assertSame('/b', $this->http->last()['body']['redirect_url']);

        $this->assertFalse($this->api->createRedirect('/same/', '/same')->success);
        $this->assertCount(1, $this->http->calls);
    }

    #[Test]
    public function it_purges_both_slash_variants_but_not_for_wildcards_or_queries(): void
    {
        $this->http->alwaysRespond(['code' => 200, 'body' => '{}']);

        $response = $this->api->purge(['/blog/post/', '/*', '/?p=1', '/', 'docs/*']);

        $this->assertTrue($response->success);
        $urls = array_map(static fn(array $c): string => $c['headers']['Quant-Url'], $this->http->calls);
        $this->assertSame(['/blog/post', '/blog/post/', '/*', '/?p=1', '/', '/docs/*'], $urls);
        $this->assertSame('https://api.quantcdn.io/v1/purge', $this->http->last()['url']);
    }

    #[Test]
    public function it_reports_purge_failures(): void
    {
        $this->http->respondOk()->respondWith(['code' => 500, 'body' => json_encode(['message' => 'edge down'])]);

        $response = $this->api->purge('/x');

        $this->assertFalse($response->success);
        $this->assertSame('Failed to purge: /x/: ' . sprintf(TransportError::SERVER, 500), $response->message);
        $this->assertSame('/x/: edge down', $response->detail);
    }

    #[Test]
    public function it_talks_to_the_search_endpoints(): void
    {
        $this->http->alwaysRespond(['code' => 200, 'body' => json_encode(['index' => ['entries' => 3]])]);

        $this->assertSame(3, $this->api->searchStatus()->data['index']['entries']);
        $this->assertSame('https://api.quantcdn.io/v1/search', $this->http->last()['url']);

        $this->api->sendSearchRecords(['a' => ['title' => 'A'], 'b' => ['title' => 'B']]);
        $this->assertSame('POST', $this->http->last()['method']);
        $this->assertSame([['title' => 'A'], ['title' => 'B']], $this->http->last()['body']);

        $this->assertSame('No records', $this->api->sendSearchRecords([])->message);

        $this->api->clearSearchIndex();
        $this->assertSame('DELETE', $this->http->last()['method']);
        $this->assertSame('https://api.quantcdn.io/v1/search/all', $this->http->last()['url']);

        $this->api->addSearchFacets(['lang_code', 'content_type', 'lang_code', 7]);
        $this->assertSame('https://api.quantcdn.io/v1/search/facet', $this->http->last()['url']);
        $this->assertSame(['lang_code', 'content_type'], $this->http->last()['body']);

        $this->api->urlMeta(['/a/', 'b']);
        $this->assertSame('https://api.quantcdn.io/v1/url-meta', $this->http->last()['url']);
        $this->assertSame(['Quant-Url' => ['/a', '/b']], $this->http->last()['body']);
    }

    #[Test]
    public function it_parses_error_bodies(): void
    {
        $this->http->respondWith(['code' => 403, 'body' => json_encode(['error' => true, 'errorMsg' => 'Invalid credentials'])]);
        $forbidden = $this->api->ping();
        $this->assertFalse($forbidden->success);
        $this->assertSame('Invalid credentials', $forbidden->message);
        $this->assertSame(403, $forbidden->statusCode);

        $this->http->respondWith(['code' => 500, 'body' => 'not json']);
        $server = $this->api->ping();
        $this->assertSame(sprintf(TransportError::SERVER, 500) . ' ' . TransportError::NEXT_TEST_AGAIN, $server->message);
        $this->assertSame('HTTP 500: not json', $server->detail);
        $this->assertSame(500, $server->statusCode);

        $this->http->respondWith(['code' => 200, 'body' => json_encode(['error' => 'Project deleted'])]);
        $this->assertSame('Project deleted', $this->api->ping()->message);

        $this->http->respondWith(['code' => 0, 'body' => '', 'error' => 'cURL error 7']);
        $transport = $this->api->ping();
        $this->assertFalse($transport->success);
        $this->assertSame('cURL error 7', $transport->message);
        $this->assertSame(0, $transport->statusCode);
    }

    /** @var array<int> */
    private array $slept = [];

    private function apiWithRetry(): QuantContentApi
    {
        return new QuantContentApi($this->mockSettings(credentials: [
            'organization' => 'acme',
            'project' => 'site',
            'token' => 'secret',
            'endpoint' => 'https://api.quantcdn.io/',
        ]), $this->http, new RetryPolicy(maxJitterMs: 0, sleep: function (int $ms): void {
            $this->slept[] = $ms;
        }));
    }

    private const TIMEOUT = [
        'code' => 0,
        'body' => '',
        'error' => TransportError::TIMEOUT,
        'detail' => 'http_request_failed: cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received',
        'transport' => true,
    ];

    #[Test]
    public function it_retries_a_publish_after_a_gateway_error(): void
    {
        $this->http->respondWith(['code' => 503, 'body' => ''])->respondWith(['code' => 502, 'body' => ''])->respondOk(['ok' => true]);

        $response = $this->apiWithRetry()->publish('/a', '<p>a</p>');

        $this->assertTrue($response->success);
        $this->assertCount(3, $this->http->calls);
        $this->assertSame([1000, 3000], $this->slept);
    }

    #[Test]
    public function it_retries_file_uploads_after_a_transport_failure(): void
    {
        $api = $this->apiWithRetry();

        $this->http->respondWith(self::TIMEOUT)->respondOk();
        $this->assertTrue($api->uploadFile('/a.txt', $this->file)->success);

        $this->http->respondWith(self::TIMEOUT)->respondOk();
        $this->assertTrue($api->uploadContents('/sitemap.xml', '<urlset/>')->success);

        $this->assertSame(['UPLOAD', 'UPLOAD', 'UPLOAD_CONTENTS', 'UPLOAD_CONTENTS'], array_column($this->http->calls, 'method'));
    }

    #[Test]
    public function it_gives_up_after_two_retries_with_a_short_message_and_the_raw_detail(): void
    {
        $this->http->alwaysRespond(self::TIMEOUT);

        $response = $this->apiWithRetry()->publish('/a', '<p>a</p>');

        $this->assertFalse($response->success);
        $this->assertCount(3, $this->http->calls);
        $this->assertSame('Quant did not answer in time.', $response->message);
        $this->assertTrue($response->transient);
        $this->assertSame(self::TIMEOUT['detail'] . ' (3 attempts)', $response->detail);
        $this->assertSame(0, $response->statusCode);
    }

    #[Test]
    public function it_does_not_retry_calls_that_are_not_publish_or_upload(): void
    {
        $api = $this->apiWithRetry();
        $this->http->alwaysRespond(['code' => 503, 'body' => '']);

        $api->unpublish('/a');
        $api->createRedirect('/a', '/b');
        $api->ping();
        $api->sendSearchRecords([['url' => '/a']]);

        $this->assertCount(4, $this->http->calls);
        $this->assertSame([], $this->slept);
    }

    #[Test]
    public function it_does_not_retry_a_client_error(): void
    {
        $this->http->alwaysRespond(['code' => 400, 'body' => json_encode(['message' => 'Bad content'])]);

        $response = $this->apiWithRetry()->publish('/a', '<p>a</p>');

        $this->assertCount(1, $this->http->calls);
        $this->assertSame('Bad content', $response->message);
        $this->assertSame('', $response->detail);
        $this->assertFalse($response->transient);
    }

    #[Test]
    public function it_hides_a_gateway_error_page_behind_a_short_message(): void
    {
        $this->http->alwaysRespond(['code' => 502, 'body' => "<html><body>\n<h1>502 Bad Gateway</h1>\n</body></html>"]);

        $response = $this->apiWithRetry()->publish('/a', '<p>a</p>');

        $this->assertSame(sprintf(TransportError::UNAVAILABLE, 502), $response->message);
        $this->assertTrue($response->transient);
        $this->assertSame('HTTP 502: 502 Bad Gateway (3 attempts)', $response->detail);
        $this->assertSame(502, $response->statusCode);
    }

    #[Test]
    public function a_non_transport_failure_is_not_retried_and_not_transient(): void
    {
        $this->http->alwaysRespond(['code' => 0, 'body' => '', 'error' => 'The request to Quant failed.', 'detail' => 'http_request_failed: Too many redirects.', 'transport' => false]);

        $response = $this->apiWithRetry()->publish('/a', '<p>a</p>');

        $this->assertCount(1, $this->http->calls);
        $this->assertFalse($response->transient);
        $this->assertSame('http_request_failed: Too many redirects.', $response->detail);
    }

    #[Test]
    public function a_failed_connection_test_says_to_test_again(): void
    {
        $this->http->respondWith(self::TIMEOUT);
        $this->assertSame('Quant did not answer in time. Test the connection again in a minute.', $this->api->ping()->message);

        $this->http->respondWith(['code' => 503, 'body' => '']);
        $this->assertSame('Quant is busy or unavailable (HTTP 503). Test the connection again in a minute.', $this->api->ping()->message);

        $this->http->respondWith(['code' => 403, 'body' => json_encode(['errorMsg' => 'Invalid credentials'])]);
        $this->assertSame('Invalid credentials', $this->api->ping()->message);
    }

    #[Test]
    public function a_failed_purge_is_transient_when_one_variant_was(): void
    {
        $this->http->respondOk()->respondWith(['code' => 504, 'body' => '']);
        $this->assertTrue($this->api->purge('/x')->transient);

        $this->http->respondOk()->respondWith(['code' => 400, 'body' => json_encode(['message' => 'bad'])]);
        $this->assertFalse($this->api->purge('/x')->transient);
    }

    #[Test]
    public function the_detail_is_added_in_brackets_only_for_administrators(): void
    {
        $this->assertSame('busy (HTTP 503: down)', ApiResponse::error('busy', 503, [], 'HTTP 503: down')->messageWithDetail());
        $this->assertSame('Bad content', ApiResponse::error('Bad content')->messageWithDetail());
    }

    #[Test]
    public function it_still_treats_an_unchanged_file_as_success_when_the_api_says_so(): void
    {
        $this->http->respondWith(['code' => 400, 'body' => json_encode(['message' => 'MD5 already matches'])]);

        $this->assertTrue($this->api->uploadFile('/a.txt', $this->file)->success);
    }

    #[Test]
    public function it_sends_nothing_when_the_guard_refuses_a_file(): void
    {
        $refusal = ApiResponse::success(['skipped' => true]);
        $guard = \Mockery::mock(\Quant\Api\FileGuardInterface::class);
        $guard->shouldReceive('refuse')->once()->with('/a.pdf', $this->file)->andReturn($refusal);
        $api = new QuantContentApi($this->mockSettings(), $this->http, RetryPolicy::none(), $guard);

        $this->assertSame($refusal, $api->uploadFile('/a.pdf', $this->file));
        $this->assertSame([], $this->http->calls);
    }
}
