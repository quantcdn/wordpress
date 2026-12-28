<?php

declare(strict_types=1);

namespace Quant\Tests\Sync;

use Brain\Monkey;
use Brain\Monkey\Filters;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Quant\Sync\ExcludedPostTypes;

#[CoversClass(ExcludedPostTypes::class)]
final class ExcludedPostTypesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void
    {
        putenv(ExcludedPostTypes::VARIABLE);
        Monkey\tearDown();
        parent::tearDown();
    }

    #[Test]
    public function it_excludes_the_infinitewp_log_by_default(): void
    {
        $this->assertSame(['iwp_log'], ExcludedPostTypes::all());
        $this->assertTrue(ExcludedPostTypes::contains('iwp_log'));
        $this->assertFalse(ExcludedPostTypes::contains('book'));
    }

    #[Test]
    public function it_adds_the_types_of_the_environment_variable(): void
    {
        putenv(ExcludedPostTypes::VARIABLE . '= fl-builder-history, book,,iwp_log');

        $this->assertSame(['iwp_log', 'fl-builder-history', 'book'], ExcludedPostTypes::all());
    }

    #[Test]
    public function it_never_excludes_posts_and_pages(): void
    {
        putenv(ExcludedPostTypes::VARIABLE . '=post,page');

        $this->assertSame(['iwp_log'], ExcludedPostTypes::all());
    }

    #[Test]
    public function a_filter_can_replace_the_list(): void
    {
        Filters\expectApplied('quant_excluded_post_types')->andReturn(['book', null, '', 'page']);

        $this->assertSame(['book'], ExcludedPostTypes::all());
    }
}
