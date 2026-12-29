<?php
/**
 * Created by PhpStorm.
 * User: julien
 * Date: 21/06/17
 * Time: 15:01
 */

namespace Tchoblond59\LaraLight\Models;

use App\Sensor;
use DB;
use App\Mqtt\MSMessage;
use App\Mqtt\MqttSender;
use Tchoblond59\LaraLight\Events\LaraLightEvent;
use Carbon\Carbon;

class LaraLight extends Sensor
{



    public function setLevel($level, $force=false)
    {
        \Log::info('Set light level to '.$level.' for sensor '.$this->name);
        $type = 'V_PERCENTAGE';
        if($force)
        {
            $type = 'V_STATUS';
        }
        $message = new MSMessage();
        $message->set($this->node_address, $this->sensor_address, $type,1);
        $message->setMessage($level);
        MqttSender::sendMessage($message);

        $config = $this->config;
        $config->on_since = Carbon::now();
        $config->state = $level;
        $config->save();

        $event = new LaraLightEvent($this, $level, $config);
        event($event);

    }

    public function config()
    {
        return $this->hasOne('Tchoblond59\LaraLight\Models\LaraLightConfig', 'relay_id');
    }

    public function pirTriggered()
    {
        $ll_config = $this->config;
        $now = Carbon::now();
        $period = $ll_config->periods()->where('from', '<=', $now->format('H:i:s'))
            ->where('to', '>=', $now->format('H:i:s'))->first();
        $light_level = $period?->light_level ?? 100;
        if ($ll_config->mode === 'auto') {
            $lux = $ll_config->loadLightSensorValue() ? $ll_config->getLux() : 0;
            if ($ll_config->lux_limit >= $lux) {
                $this->setLevel($light_level);
            }
        } elseif ($ll_config->mode === 'time' && $period) {
            $this->setLevel($light_level);
        }
    }
}
