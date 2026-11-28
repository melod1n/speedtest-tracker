<?php

namespace App\Actions;

use App\Actions\Ookla\RunSpeedtest;
use App\Actions\OpenSpeedTest\RunOpenSpeedTest;
use Cron\CronExpression;
use Lorisleiva\Actions\Concerns\AsAction;

class CheckForScheduledSpeedtests
{
    use AsAction;

    public function handle(): void
    {
        $schedule = config('speedtest.schedule');

        if (filled($schedule) && $schedule !== false) {
            RunSpeedtest::runIf(
                $this->isSpeedtestDue(schedule: $schedule),
                scheduled: true,
            );
        }

        $openSpeedTestSchedule = config('speedtest.openspeedtest.schedule');
        if (filled(config('speedtest.openspeedtest.url')) && filled($openSpeedTestSchedule)) {
            if ($this->isSpeedtestDue(schedule: $openSpeedTestSchedule)) {
                app(RunOpenSpeedTest::class)->handle(scheduled: true);
            }
        }
    }

    private function isSpeedtestDue(string $schedule): bool
    {
        $cron = new CronExpression($schedule);

        return $cron->isDue(
            currentTime: now(),
            timeZone: config('app.display_timezone')
        );
    }
}
