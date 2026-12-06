<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Console;

use Illuminate\Support\Facades\Artisan;
use Justrau\Orrery\Tests\Support\FreshSchema;
use Justrau\Orrery\Tests\Support\UsesPrivateSkeleton;
use Justrau\Orrery\Tests\TestCase;

/**
 * orrery:install validates the retention policy (at the
 * maintenance and install entry points) and the worker pools. The install writes into a private
 * skeleton copy (Support\UsesPrivateSkeleton).
 */
#[FreshSchema]
final class InstallRetentionReportTest extends TestCase
{
    use UsesPrivateSkeleton;

    protected function setUp(): void
    {
        $this->startPrivateSkeleton();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->endPrivateSkeleton();
        }
    }

    /**
     * Rejects: an install that accepts a negative or missing retention.
     */
    public function test_install_reports_an_invalid_retention_policy(): void
    {
        self::assertSame(realpath((string) self::privateSkeleton()), realpath(base_path()));

        self::assertSame(0, Artisan::call('orrery:install'));
        self::assertStringContainsString('retention policy is valid', Artisan::output());

        $this->app['config']->set('orrery.trim', ['completed' => -1] + (array) $this->app['config']->get('orrery.trim'));
        $this->app['config']->set('orrery.trim.unknown', null);

        self::assertSame(0, Artisan::call('orrery:install'));
        $output = Artisan::output();

        self::assertStringContainsString('retention policy is invalid', $output);
        self::assertStringContainsString('trim.completed', $output);
        self::assertStringContainsString('trim.unknown', $output);
    }

    /**
     * Rejects: an install that reports the fence retention as the retention of finished operations (the tick
     * trims those by orrery.operations.retention_days), that swaps the two keys, or that reads a key with
     * another rule than the tick's (a 0 or a fraction the tick keeps, shown as the default).
     * a negative or non-numeric value that is not shown as the default of 30 (the tick would move a negative
     * cutoff into the future), or a bulk-run line without the tick's one-hour floor.
     * Still passes: an install that shows a non-numeric value as the default of 30 without a warning.
     */
    public function test_install_reports_the_fence_and_the_operation_retention_separately(): void
    {
        $this->app['config']->set('orrery.retry.fence_retention_days', 30);
        $this->app['config']->set('orrery.operations.retention_days', 7);

        self::assertSame(0, Artisan::call('orrery:install'));
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

        self::assertMatchesRegularExpression('/Fence rows are kept \.* 30 days/', $output);
        self::assertMatchesRegularExpression('/Finished operations and bulk runs are kept from their start(?: \.*)? 7 days\b(?! \(bulk)/', $output);
        self::assertStringNotContainsString('Fence rows and finished operations', $output);

        $this->app['config']->set('orrery.retry.fence_retention_days', 0);
        $this->app['config']->set('orrery.operations.retention_days', 1.5);

        self::assertSame(0, Artisan::call('orrery:install'));
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

        self::assertMatchesRegularExpression('/Fence rows are kept \.* 0 days/', $output);
        self::assertMatchesRegularExpression('/Finished operations and bulk runs are kept from their start(?: \.*)? 1\.5 days\b(?! \(bulk)/', $output);

        $this->app['config']->set('orrery.retry.fence_retention_days', -1);
        $this->app['config']->set('orrery.operations.retention_days', 'abc');

        self::assertSame(0, Artisan::call('orrery:install'));
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

        self::assertMatchesRegularExpression('/Fence rows are kept \.* 30 days/', $output, 'A negative value reads as the default.');
        self::assertMatchesRegularExpression('/Finished operations and bulk runs are kept from their start(?: \.*)? 30 days/', $output, 'A non-numeric value reads as the default.');

        $this->app['config']->set('orrery.operations.retention_days', 0);

        self::assertSame(0, Artisan::call('orrery:install'));
        $output = (string) preg_replace('/\s+/', ' ', Artisan::output());

        self::assertMatchesRegularExpression('/Finished operations and bulk runs are kept from their start(?: \.*)? 0 days \(bulk runs at least 1 hour\)/', $output);
    }

    /**
     * Rejects: an install that does not report invalid worker pools with their field, that fails on them (they
     * are a warning, as the retention policy), or that prints a pools line when none are declared.
     */
    public function test_install_reports_invalid_worker_pools(): void
    {
        self::assertSame(0, Artisan::call('orrery:install'));
        self::assertStringNotContainsString('worker pools', Artisan::output());

        $this->app['config']->set('orrery.workers.pools', ['default' => ['connection' => 'database', 'queues' => ['default'], 'processes' => 2]]);
        self::assertSame(0, Artisan::call('orrery:install'));
        self::assertStringContainsString('The worker pools are valid', Artisan::output());

        $this->app['config']->set('orrery.workers.pools', ['default' => ['connection' => 'database', 'queues' => ['default'], 'processes' => 0]]);
        self::assertSame(0, Artisan::call('orrery:install'));
        $output = Artisan::output();

        self::assertStringContainsString('The worker pools are invalid', $output);
        self::assertStringContainsString('orrery.workers.pools.default.processes', $output);

        // A timeout within 10 s of retry_after (90 here) is a warning, and the pool stays valid.
        $this->app['config']->set('orrery.workers.pools', ['default' => ['connection' => 'database', 'queues' => ['default'], 'processes' => 2, 'timeout' => 85]]);
        self::assertSame(0, Artisan::call('orrery:install'));
        $output = Artisan::output();
        self::assertStringContainsString('orrery.workers.pools.default.timeout', $output);
        self::assertStringContainsString('The worker pools are valid', $output);
    }

    /**
     * Rejects: an install that does not warn about an ORRERY_PING_LONG_WAITS value it does not understand (the check
     * then stays on), or that warns about a known on or off word.
     */
    public function test_install_warns_about_an_unknown_long_waits_value(): void
    {
        foreach (['on', 'off', 'false', null] as $known) {
            $this->app['config']->set('orrery.ping.long_waits', $known);
            self::assertSame(0, Artisan::call('orrery:install'));
            self::assertStringNotContainsString('ORRERY_PING_LONG_WAITS', Artisan::output());
        }

        $this->app['config']->set('orrery.ping.long_waits', 'ture');
        self::assertSame(0, Artisan::call('orrery:install'));
        $output = Artisan::output();
        self::assertStringContainsString('ORRERY_PING_LONG_WAITS holds a value Orrery does not understand', $output);
        self::assertStringNotContainsString('ture', $output);
    }

    /**
     * Rejects: an install that does not warn about a ping token that is too short (the route stays off), or that
     * warns when no token is set.
     */
    public function test_install_warns_about_a_short_ping_token(): void
    {
        self::assertSame(0, Artisan::call('orrery:install'));
        self::assertStringNotContainsString('ORRERY_PING_TOKEN', Artisan::output());

        $this->app['config']->set('orrery.ping.token', 'short');
        self::assertSame(0, Artisan::call('orrery:install'));
        self::assertStringContainsString('ORRERY_PING_TOKEN is shorter than 32 characters', Artisan::output());

        // A long token on the harness's array store: the limit keeps nothing between requests.
        $this->app['config']->set('orrery.ping.token', str_repeat('t', 40));
        self::assertSame(0, Artisan::call('orrery:install'));
        self::assertStringContainsString('keeps nothing between requests', Artisan::output());

        $this->app['config']->set('cache.limiter', 'no_such_store');
        self::assertSame(0, Artisan::call('orrery:install'));
        self::assertStringContainsString('no_such_store', Artisan::output());
    }
}
