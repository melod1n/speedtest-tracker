<?php

use App\\Actions\\OpenSpeedTest\\RunOpenSpeedTest;
use App\\Enums\\ResultService;
use App\\Events\\SpeedtestCompleted;
use App\\Events\\SpeedtestFailed;
use App\\Events\\SpeedtestRunning;
use App\\Models\\Result;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Http\\Client\\Request;
use Illuminate\\Support\\Facades\\Event;
use Illuminate\\Support\\Facades\\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('speedtest.openspeedtest.url', 'http://ost.test:3000');
});

test('saves OpenSpeedTest measurements in the existing result schema', function () {
    Event::fake([SpeedtestRunning::class, SpeedtestCompleted::class]);
    Http::fake(fn (Request $request) => match (parse_url($request->url(), PHP_URL_PATH)) {
        '/' => Http::response('ok'),
        '/downloading' => Http::response(str_repeat('d', 1024)),
        '/upload' => Http::response('', 200),
        default => Http::response('', 404),
    });

    $result = app(RunOpenSpeedTest::class)->handle(scheduled: true);

    expect($result->service)->toBe(ResultService::OpenSpeedTest)
        ->and($result->status->value)->toBe('completed')
        ->and($result->download)->toBeGreaterThan(0)
        ->and($result->upload)->toBeGreaterThan(0)
        ->and($result->download_bytes)->toBe(4096)
        ->and($result->upload_bytes)->toBe(4 * 1024 * 1024)
        ->and(data_get($result->data, 'ping.jitter'))->toBeGreaterThanOrEqual(0);

    Event::assertDispatched(SpeedtestCompleted::class);
});

test('marks unreachable OpenSpeedTest server as failed without saving zero speeds as success', function () {
    Event::fake([SpeedtestRunning::class, SpeedtestFailed::class]);
    Http::fake(['ost.test/*' => Http::response('', 503)]);

    expect(fn () => app(RunOpenSpeedTest::class)->handle())
        ->toThrow(RuntimeException::class);

    $result = Result::query()->firstOrFail();

    expect($result->status->value)->toBe('failed')
        ->and($result->download)->toBeNull()
        ->and($result->upload)->toBeNull();

    Event::assertDispatched(SpeedtestFailed::class);
});
