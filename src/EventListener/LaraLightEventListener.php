<?php

namespace Tchoblond59\LaraLight\EventListener;

use App\Events\MSMessageEvent;
use App\Sensor;
use Illuminate\Support\Facades\Cache;
use Tchoblond59\LaraLight\UltiLightReport;
use App\Plugin;
use Tchoblond59\LaraLight\LaraLightPlugin;
use LaraHome\Contracts\Events\MotionDetected;

final class LaraLightEventListener
{
    public function handle(MSMessageEvent $event): void
    {
        if ((int) $event->commande === 1 && (int) $event->type === 47
            && UltiLightReport::address((int) $event->sensor_adress)
            && UltiLightReport::parse((string) $event->valeur)?->code !== null) {
            Cache::forget("laralight:last-error:{$event->node_address}:{$event->sensor_adress}");
            return;
        }

        if ((int) $event->commande === 1 && (int) $event->type >= 24 && (int) $event->type <= 27) {
            if (!config('plugins.preview') && Plugin::isEnabled(LaraLightPlugin::ID)) {
                app(\Tchoblond59\LaraLight\DimmerSync::class)->receive($event);
            }
            return;
        }

        if ((int) $event->commande !== 1 || (int) $event->type !== 16 || (string) $event->valeur !== '1') {
            return;
        }

        if (config('plugins.preview') || !Plugin::isEnabled(LaraLightPlugin::ID)) {
            return;
        }

        $id = Sensor::where('node_address', $event->node_address)
            ->where('sensor_address', $event->sensor_adress)->value('id');
        if ($id !== null) {
            event(new MotionDetected((int) $id));
        }
    }
}
