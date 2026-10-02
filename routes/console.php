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
