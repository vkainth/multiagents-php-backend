<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('stats:warm')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('google:fetch-reviews')->weeklyOn(1, '04:00')->withoutOverlapping();
Schedule::command('seo:warm-for-sale-stats')->cron('*/20 * * * *')->withoutOverlapping();
Schedule::command('sitemap:ping')->dailyAt('05:00')->withoutOverlapping();
Schedule::command('agent:import-testimonials')->weeklyOn(1, '02:00')->withoutOverlapping();

// Municipal development applications. Weekly is plenty - a rezoning takes months, and
// the feed is the city's, not ours to hammer.
Schedule::command('developments:import')->weeklyOn(2, '03:30')->withoutOverlapping();

// buildings:enrich is deliberately NOT scheduled — run it by hand:
//   /opt/cpanel/ea-php83/root/usr/bin/php artisan buildings:enrich
// It is idempotent (every write is guarded on the field being empty), so re-running it
// costs nothing. The consequence of leaving it unscheduled is that newly-discovered
// buildings stay bare until someone runs it.

// ---------------------------------------------------------------------------------------
// Jobs that ran from websitemanager's crontab on the old box (server time = Vancouver),
// moved here for the Coolify scheduler container. Times are unchanged; the app timezone
// is UTC, so each one pins America/Vancouver. [2026-12-15]
// ---------------------------------------------------------------------------------------
$vancouver = 'America/Vancouver';

Schedule::command('articles:generate --mode=monthly')->monthlyOn(1, '04:00')->timezone($vancouver)
    ->appendOutputTo(storage_path('logs/articles-cron.log'));
Schedule::command('articles:generate --mode=spotlights')->weeklyOn(1, '04:15')->timezone($vancouver)
    ->appendOutputTo(storage_path('logs/articles-cron.log'));
Schedule::command('articles:generate --mode=weekly-pulse')->weeklyOn(1, '05:00')->timezone($vancouver)
    ->appendOutputTo(storage_path('logs/articles-cron.log'));

Schedule::command('report:daily-funnel')->dailyAt('08:00')->timezone($vancouver)
    ->appendOutputTo(storage_path('logs/funnel-report.log'));

// Charges agents: must run on ONE server only (turn the old crontab line off at cutover).
Schedule::command('billing:run-monthly')->dailyAt('06:00')->timezone($vancouver)->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/billing.log'));

// Was ~/refresh_suite_flags.php (every 2h, plus a nightly full rebuild).
Schedule::command('suite-flags:refresh')->cron('0 */2 * * *')->timezone($vancouver)->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/suite-flags.log'));
Schedule::command('suite-flags:refresh --full')->dailyAt('03:45')->timezone($vancouver)->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/suite-flags.log'));

// Was ~/price-alert-cron.php.
Schedule::exec(PHP_BINARY . ' ' . base_path('scripts/price-alert-cron.php'))->dailyAt('06:00')->timezone($vancouver)
    ->appendOutputTo(storage_path('logs/price-alert.log'));

// Was ~/warm-cache.sh: pre-warm the slow per-agent endpoints sswr calls. WARM_CACHE_BASE_URL
// is the web container as seen from the scheduler.
Schedule::call(function () {
    $base = rtrim(env('WARM_CACHE_BASE_URL', 'http://web:8080'), '/') . '/api-internal/agent';
    foreach (['saeed-farhani-ppqu', 'sharene'] as $slug) {
        foreach (['stats', 'market-report'] as $ep) {
            try {
                $code = \Illuminate\Support\Facades\Http::timeout(60)
                    ->withHeaders(['Host' => 'website.pixilink.com'])
                    ->get("$base/$slug/$ep")->status();
            } catch (\Throwable $e) {
                $code = 'error: ' . $e->getMessage();
            }
            logger()->info("warm-cache $slug/$ep -> $code");
        }
    }
})->name('warm-agent-cache')->dailyAt('03:15')->timezone($vancouver)->withoutOverlapping();
