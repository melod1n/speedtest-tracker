<?php

namespace App\Actions\OpenSpeedTest;

use App\Enums\ResultService;
use App\Enums\ResultStatus;
use App\Events\SpeedtestCompleted;
use App\Events\SpeedtestFailed;
use App\Events\SpeedtestRunning;
use App\Models\Result;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Throwable;

class RunOpenSpeedTest
{
    public function handle(bool $scheduled = false, ?int $dispatchedBy = null): Result
    {
        $baseUrl = rtrim((string) config('speedtest.openspeedtest.url'), '/');
        $parts = parse_url($baseUrl);
        if (! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host']) || isset($parts['user'])) {
            throw new \RuntimeException('SPEEDTEST_OPENSPEEDTEST_URL must be an administrator-configured HTTP or HTTPS URL.');
        }

        $result = Result::create([
            'service' => ResultService::OpenSpeedTest,
            'status' => ResultStatus::Running,
            'scheduled' => $scheduled,
            'dispatched_by' => $dispatchedBy,
            'data' => ['server' => ['name' => $baseUrl, 'url' => $baseUrl], 'type' => 'openspeedtest'],
        ]);
        SpeedtestRunning::dispatch($result);

        try {
            $latencies = [];
            for ($i = 0; $i < 5; $i++) {
                $started = hrtime(true);
                $response = Http::connectTimeout(3)->timeout(5)->get($baseUrl.'/');
                if (! $response->successful()) {
                    throw new \RuntimeException('OpenSpeedTest server returned HTTP '.$response->status().' during latency check.');
                }
                $latencies[] = (hrtime(true) - $started) / 1_000_000;
            }

            $started = hrtime(true);
            $downloads = Http::pool(fn (Pool $pool) => collect(range(1, 4))
                ->map(fn () => $pool->connectTimeout(3)->timeout(20)->get($baseUrl.'/downloading'))
                ->all());
            $downloadSeconds = max((hrtime(true) - $started) / 1_000_000_000, 0.001);
            $downloadBytes = 0;
            foreach ($downloads as $response) {
                if (! $response->successful()) {
                    throw new \RuntimeException('OpenSpeedTest download endpoint returned HTTP '.$response->status().'.');
                }
                $downloadBytes += strlen($response->body());
            }

            $payload = random_bytes(1024 * 1024);
            $started = hrtime(true);
            $uploads = Http::pool(fn (Pool $pool) => collect(range(1, 4))
                ->map(fn () => $pool->connectTimeout(3)->timeout(20)->withBody($payload, 'application/octet-stream')->post($baseUrl.'/upload'))
                ->all());
            $uploadSeconds = max((hrtime(true) - $started) / 1_000_000_000, 0.001);
            foreach ($uploads as $response) {
                if (! $response->successful()) {
                    throw new \RuntimeException('OpenSpeedTest upload endpoint returned HTTP '.$response->status().'.');
                }
            }

            if ($downloadBytes < 1) {
                throw new \RuntimeException('OpenSpeedTest returned no measurable download data.');
            }

            $ping = array_sum($latencies) / count($latencies);
            $differences = [];
            for ($i = 1; $i < count($latencies); $i++) {
                $differences[] = abs($latencies[$i] - $latencies[$i - 1]);
            }
            $jitter = array_sum($differences) / count($differences);
            $uploadBytes = strlen($payload) * count($uploads);
            $downloadRate = (int) round($downloadBytes / $downloadSeconds);
            $uploadRate = (int) round($uploadBytes / $uploadSeconds);

            $result->update([
                'ping' => $ping,
                'download' => $downloadRate,
                'upload' => $uploadRate,
                'download_bytes' => $downloadBytes,
                'upload_bytes' => $uploadBytes,
                'data' => [
                    'type' => 'openspeedtest',
                    'server' => ['name' => $baseUrl, 'url' => $baseUrl],
                    'ping' => ['latency' => $ping, 'jitter' => $jitter],
                    'download' => ['bytes' => $downloadBytes, 'bandwidth' => $downloadRate],
                    'upload' => ['bytes' => $uploadBytes, 'bandwidth' => $uploadRate],
                ],
                'status' => ResultStatus::Completed,
            ]);
            SpeedtestCompleted::dispatch($result);

            return $result;
        } catch (Throwable $e) {
            $result->update([
                'status' => ResultStatus::Failed,
                'data' => array_merge($result->data ?? [], ['type' => 'log', 'level' => 'error', 'message' => $e->getMessage()]),
            ]);
            SpeedtestFailed::dispatch($result);

            throw $e;
        }
    }
}
