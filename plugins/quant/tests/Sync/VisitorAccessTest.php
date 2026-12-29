<?php

declare(strict_types=1);

namespace Quant\Tests\Sync;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Quant\Sync\FetchResult;
use Quant\Sync\InternalFetcher;
use Quant\Sync\VisitorAccess;
use RuntimeException;

#[CoversClass(VisitorAccess::class)]
final class VisitorAccessTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const PATH = '/wp-content/uploads/formidable/2/form.pdf';

    private InternalFetcher&Mockery\MockInterface $fetcher;
    private VisitorAccess $access;
    private string $uploads;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->uploads = sys_get_temp_dir() . '/uploads-' . uniqid();
        mkdir($this->uploads);
        $this->file = $this->uploads . '/form.pdf';
        file_put_contents($this->file, 'private');
        Functions\when('wp_get_upload_dir')->justReturn(['basedir' => $this->uploads]);
        $this->fetcher = Mockery::mock(InternalFetcher::class);
        $this->access = new VisitorAccess($this->fetcher);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->uploads . '/*') ?: []);
        rmdir($this->uploads);
        Monkey\tearDown();
        parent::tearDown();
    }

    private function answer(int $status, string $type = 'application/pdf'): void
    {
        $this->fetcher->shouldReceive('fetchAsVisitor')->once()->andReturn(new FetchResult($status, 'x', $type));
    }

    #[Test]
    #[DataProvider('servedStatuses')]
    public function it_allows_a_file_that_a_visitor_can_open(int $status): void
    {
        $this->answer($status);
        $this->assertNull($this->access->refuse(self::PATH, $this->file));
    }

    /** @return array<string, array{int}> */
    public static function servedStatuses(): array
    {
        return ['whole file' => [200], 'first byte' => [206], 'empty file' => [416]];
    }

    #[Test]
    #[DataProvider('protectedAnswers')]
    public function it_skips_a_file_that_a_visitor_cannot_open(int $status, string $type): void
    {
        $this->answer($status, $type);
        $response = $this->access->refuse(self::PATH, $this->file);

        $this->assertNotNull($response);
        $this->assertTrue($response->success);
        $this->assertTrue($response->data[VisitorAccess::SKIPPED]);
        $this->assertStringContainsString((string) $status, $response->message);
    }

    /** @return array<string, array{int, string}> */
    public static function protectedAnswers(): array
    {
        return [
            'forbidden' => [403, 'text/html'],
            'login required' => [401, 'text/html'],
            'hidden' => [404, 'text/html'],
            'redirect to login' => [302, 'text/html'],
            'login page with status 200' => [200, 'text/html; charset=UTF-8'],
        ];
    }

    #[Test]
    #[DataProvider('unclearStatuses')]
    public function it_fails_and_uploads_nothing_when_the_answer_is_not_clear(int $status): void
    {
        $this->answer($status);
        $response = $this->access->refuse(self::PATH, $this->file);

        $this->assertNotNull($response);
        $this->assertFalse($response->success);
        $this->assertTrue($response->transient);
    }

    /** @return array<string, array{int}> */
    public static function unclearStatuses(): array
    {
        return ['no status' => [0], 'rate limit' => [429], 'server error' => [500], 'overload' => [503]];
    }

    #[Test]
    public function it_fails_when_the_web_server_does_not_answer(): void
    {
        $this->fetcher->shouldReceive('fetchAsVisitor')->once()->andThrow(new RuntimeException('no route'));
        $response = $this->access->refuse(self::PATH, $this->file);

        $this->assertFalse($response?->success);
        $this->assertSame('no route', $response?->detail);
    }

    #[Test]
    public function it_does_not_ask_for_files_outside_the_uploads_folder(): void
    {
        $this->fetcher->shouldNotReceive('fetchAsVisitor');
        $this->assertNull($this->access->refuse('/wp-content/themes/t/style.css', __FILE__));
        $this->assertNull($this->access->refuse('/x', $this->uploads . '-other/form.pdf'));
    }

    #[Test]
    public function it_checks_a_file_that_is_reached_through_a_symbolic_link(): void
    {
        $link = $this->uploads . '-link';
        symlink($this->uploads, $link);
        $this->answer(403);

        try {
            $this->assertNotNull($this->access->refuse(self::PATH, $link . '/form.pdf'));
        } finally {
            unlink($link);
        }
    }

    #[Test]
    public function it_encodes_the_path_one_time(): void
    {
        $this->fetcher->shouldReceive('fetchAsVisitor')->twice()->with('/uploads/My%20form%20%C3%A9.pdf')->andReturn(new FetchResult(200, 'x', 'application/pdf'));
        $this->access->refuse('/uploads/My form é.pdf', $this->file);
        $this->access->refuse('/uploads/My%20form%20%C3%A9.pdf', $this->file);
    }

    #[Test]
    public function a_filter_can_change_the_decision(): void
    {
        $this->answer(403);
        Filters\expectApplied('quant_visitor_can_open_file')->once()->with(false, self::PATH, 403)->andReturn(true);
        $this->assertNull($this->access->refuse(self::PATH, $this->file));
    }
}
