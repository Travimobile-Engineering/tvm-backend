<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker;

use App\Models\Emf\Alert;
use App\Services\Emf\EmfAlertService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AlertStreamController extends EmfApiController
{
    public function __construct(private readonly EmfAlertService $alerts) {}

    public function __invoke(Request $request): StreamedResponse
    {
        $stateCode = (string) $this->officer($request)->state_code;
        $options = $this->options($request);

        return response()->stream(function () use ($stateCode, $options): void {
            $this->stream($stateCode, $options);
        }, 200, $this->headers());
    }

    /**
     * @param  array{since: Carbon, duration: int, poll: int, retry: int}  $options
     */
    private function stream(string $stateCode, array $options): void
    {
        $this->writeRetry($options['retry']);
        $this->emit('ready', [
            'serverTime' => now()->toIso8601String(),
            'stateCode' => $stateCode,
            'streamSeconds' => $options['duration'],
        ]);

        $deadline = microtime(true) + $options['duration'];
        $cursor = ['time' => $options['since'], 'id' => null];

        while (! connection_aborted() && microtime(true) < $deadline) {
            $cursor = $this->publishChanges($stateCode, $cursor);
            $this->flushOutput();
            $this->pause($deadline, $options['poll']);
        }
    }

    /**
     * @param  array{time: Carbon, id: string|null}  $cursor
     * @return array{time: Carbon, id: string|null}
     */
    private function publishChanges(string $stateCode, array $cursor): array
    {
        $alerts = $this->changedAlerts($stateCode, $cursor);

        foreach ($alerts as $alert) {
            $updatedAt = $alert->updated_at;

            if ($updatedAt === null) {
                continue;
            }

            $this->emit($this->eventName($alert), $this->payload($alert));

            $cursor = ['time' => $updatedAt, 'id' => $alert->id];
        }

        if ($alerts->isEmpty()) {
            echo ': ping '.now()->toIso8601String()."\n\n";
        }

        return $cursor;
    }

    /**
     * @param  array{time: Carbon, id: string|null}  $cursor
     * @return Collection<int, Alert>
     */
    private function changedAlerts(string $stateCode, array $cursor): Collection
    {
        $query = Alert::query()
            ->with('dutyPoint')
            ->where('state_code', $stateCode)
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(50);

        if ($cursor['id'] === null) {
            return $query->where('updated_at', '>', $cursor['time'])->get();
        }

        return $query
            ->where(fn (Builder $builder) => $builder
                ->where('updated_at', '>', $cursor['time'])
                ->orWhere(fn (Builder $inner) => $inner
                    ->where('updated_at', '=', $cursor['time'])
                    ->where('id', '>', $cursor['id'])))
            ->get();
    }

    private function eventName(Alert $alert): string
    {
        if ($alert->created_at === null || $alert->updated_at === null) {
            return 'alert.updated';
        }

        return $alert->created_at->equalTo($alert->updated_at) ? 'alert.raised' : 'alert.updated';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function emit(string $event, array $data): void
    {
        echo 'event: '.$event."\n";
        echo 'data: '.json_encode($data, JSON_UNESCAPED_SLASHES)."\n\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Alert $alert): array
    {
        $latitude = $alert->latitude ?? data_get($alert, 'dutyPoint.latitude');
        $longitude = $alert->longitude ?? data_get($alert, 'dutyPoint.longitude');

        return [
            'alertId' => $alert->id,
            'alertNumber' => $alert->alert_number,
            'type' => $alert->type,
            'severity' => $this->alerts->severity($alert),
            'title' => $alert->title,
            'mode' => $alert->mode,
            'status' => $alert->status,
            'detectedAt' => $alert->detected_at->toIso8601String(),
            'updatedAt' => $alert->updated_at?->toIso8601String(),
            'dutyPointId' => $alert->duty_point_id,
            'latitude' => $latitude !== null ? (float) $latitude : null,
            'longitude' => $longitude !== null ? (float) $longitude : null,
        ];
    }

    /**
     * @return array{since: Carbon, duration: int, poll: int, retry: int}
     */
    private function options(Request $request): array
    {
        return [
            'since' => $this->since($request->query('updatedSince')),
            'duration' => max(5, (int) config('emf.console.stream_seconds', 25)),
            'poll' => max(1, (int) config('emf.console.stream_poll_seconds', 3)),
            'retry' => max(1, (int) config('emf.console.stream_reconnect_seconds', 5)) * 1000,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'X-Accel-Buffering' => 'no',
            'Connection' => 'keep-alive',
        ];
    }

    private function writeRetry(int $retry): void
    {
        echo 'retry: '.$retry."\n\n";
    }

    private function flushOutput(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    }

    private function pause(float $deadline, int $poll): void
    {
        if (microtime(true) + $poll < $deadline) {
            sleep($poll);
        }
    }

    private function since(mixed $raw): Carbon
    {
        if (is_string($raw) && trim($raw) !== '') {
            try {
                return Carbon::parse($raw);
            } catch (\Throwable) {
                // Fall through to the default window when the cursor is malformed.
            }
        }

        return now()->subMinutes(5);
    }
}
