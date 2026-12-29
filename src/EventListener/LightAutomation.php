<?php

namespace Tchoblond59\LaraLight\EventListener;

use App\Plugin;
use App\Sensor;
use Illuminate\Support\Facades\DB;
use LaraHome\Contracts\Events\IlluminanceChanged;
use LaraHome\Contracts\Events\MotionDetected;
use LaraHome\Contracts\Events\PresenceChanged;
use Tchoblond59\LaraLight\LaraLightPlugin;
use Tchoblond59\LaraLight\Models\LaraLightConfig;

final class LightAutomation
{
    public function handle(MotionDetected|PresenceChanged|IlluminanceChanged $event): void
    {
        if (config('plugins.preview') || !Plugin::isEnabled(LaraLightPlugin::ID)) {
            return;
        }
        $id = $event->sensorId;
        if (!Sensor::whereKey($id)->exists()) {
            return;
        }

        $observations = DB::table('ll_observations');
        if ($event instanceof IlluminanceChanged) {
            $observations->upsert([['sensor_id' => $id, 'lux' => $event->lux]], ['sensor_id'], ['lux']);
            return;
        }

        if ($event instanceof PresenceChanged) {
            $previous = $observations->where('sensor_id', $id)->value('present');
            if ($previous !== null && (bool) $previous === $event->present) {
                return;
            }
            $observations->upsert([['sensor_id' => $id, 'present' => $event->present]], ['sensor_id'], ['present']);
            if (!$event->present && $previous === null) {
                return;
            }
        }

        $configs = LaraLightConfig::whereIn('mode', ['auto', 'time'])
            ->where(fn ($query) => $query->where('pir_sensor_id', $id)
                ->orWhereHas('extraDetectors', fn ($sensors) => $sensors->whereKey($id)))
            ->with(['sensor', 'extraDetectors'])->get();

        foreach ($configs as $config) {
            if ($event instanceof PresenceChanged && !$event->present) {
                if ($config->state && !$config->occupied()) {
                    $config->update(['on_since' => now()]);
                }
                continue;
            }

            if ($config->state) {
                // A fresh pulse extends the delay even if the light itself raised the lux reading.
                $config->update(['on_since' => now()]);
            } else {
                $config->sensor->pirTriggered();
            }
        }
    }
}
