<?php

declare(strict_types=1);

namespace Tchoblond59\LaraLight;

use App\Message;
use App\Sensor;
use App\SensorState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use LaraHome\Contracts\Data\DeviceState;
use LaraHome\Contracts\Devices\HasState;

final readonly class UltiLightDiagnostic implements HasState
{
    public const TIMEOUT = 180;
    private const HEARTBEAT_TIMEOUT = 660;

    public function __construct(private Sensor $sensor, private ?Collection $readings = null) {}

    public function id(): string
    {
        return (string) $this->sensor->id;
    }

    public function errors(): Builder
    {
        return Message::where('node_address', $this->sensor->node_address)
            ->where('sensor_address', $this->sensor->sensor_address)
            ->where('command', 1)->where('type', 47)->where('value', 'like', 'ERR c=% e=%')
            ->latest()->latest('id');
    }

    public function ackMinutes(): ?int
    {
        $end = now()->startOfMinute();
        $rows = Message::where('node_address', $this->sensor->node_address)
            ->where('sensor_address', $this->sensor->sensor_address)
            ->where('command', 1)->where('type', 24)
            ->where('created_at', '>=', $end->copy()->subHours(24))->where('created_at', '<', $end)
            ->select(['value', 'created_at'])->toBase()->cursor();
        $minutes = [];
        $sampled = false;
        foreach ($rows as $row) {
            $sample = UltiLightTelemetry::decode(24, $row->value);
            if ($sample) {
                $sampled = true;
                if ($sample['code'] === null && $sample['ackAge'] !== null) {
                    $minutes[substr($row->created_at, 0, 16)] = true;
                }
            }
        }

        return $sampled ? count($minutes) : null;
    }

    public function state(): DeviceState
    {
        $child = (int) $this->sensor->sensor_address;
        $address = UltiLightReport::address($child);
        $reading = $address ? SensorState::reading($this->sensor, 47, $this->readings) : null;
        $report = UltiLightReport::parse((string) $reading?->value);
        $seen = $reading?->received_at;
        $lastError = null;
        if ($address) {
            $key = "laralight:last-error:{$this->sensor->node_address}:$child";
            if ($report?->code !== null) {
                $lastError = $seen?->toISOString();
            } else {
                // Keep historical scans off the hot path, including when there has never been an error.
                $lastError = Cache::remember($key, 300, fn () => $this->errors()->first()?->created_at?->toISOString() ?? '') ?: null;
            }
        }

        $telemetry = $report ? UltiLightTelemetry::snapshot($this->sensor, $this->readings, $reading) : [];

        $pulse = $address ? SensorState::reading($this->sensor, 27, $this->readings) : null;
        $heartbeat = $pulse ? UltiLightTelemetry::decode(27, $pulse->value) : null;
        $timeout = self::TIMEOUT;
        if ($heartbeat && (!$reading || $pulse->message_id > $reading->message_id)) {
            $seen = $pulse->received_at;
            $telemetry = $heartbeat + $telemetry;
            if ($heartbeat['code'] === null) {
                $telemetry['sharedFault'] = false;
            }
        }
        if ($heartbeat && (!$reading || $pulse->received_at->gte($reading->received_at->copy()->subSeconds(self::HEARTBEAT_TIMEOUT)))) {
            $timeout = self::HEARTBEAT_TIMEOUT;
        }

        return new DeviceState($this->id(), $telemetry + [
            'address' => $address,
            'errors' => $report?->errors,
            'code' => $report?->code,
            'detail' => $report?->detail(),
            'seen' => $seen?->toISOString(),
            'lastError' => $lastError,
            'timeout' => $timeout,
            'reportAt' => $reading?->received_at?->toISOString(),
        ], available: ($report !== null || $heartbeat) && (!$telemetry || $telemetry['code'] === null) && $seen?->gt(now()->subSeconds($timeout)),
            lastSeen: $seen?->toDateTimeImmutable());
    }
}
