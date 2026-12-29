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

        return new DeviceState($this->id(), [
            'address' => $address,
            'errors' => $report?->errors,
            'code' => $report?->code,
            'detail' => $report?->detail(),
            'seen' => $seen?->toISOString(),
            'lastError' => $lastError,
            'timeout' => self::TIMEOUT,
        ], available: $report !== null && $seen?->gt(now()->subSeconds(self::TIMEOUT)),
            lastSeen: $seen?->toDateTimeImmutable());
    }
}
