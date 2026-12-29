<?php

namespace Tchoblond59\LaraLight;

use App\Events\MSMessageEvent;
use App\Mqtt\MSMessage;
use App\Mqtt\MqttSender;
use App\Plugin;
use Illuminate\Validation\ValidationException;
use App\Sensor;
use Illuminate\Support\Facades\DB;
use Tchoblond59\LaraLight\Models\LaraLightConfig;

final class DimmerSync
{
    // MySensors V_VAR1..4, in firmware order.
    private const FIELDS = ['dimmer_delay', 'level_min', 'level_max', 'enable_delay'];
    private const LIMITS = [255, 100, 100, 1];
    private const ATTEMPTS = 3;

    private function child(int $light, int $index): int
    {
        return match (true) {
            $light >= 10 && $light <= 13 => 30 + 4 * ($light - 10) + $index,
            $light >= 20 && $light <= 23 => 60 + 4 * ($light - 20) + $index,
            default => $light, // Older dimmers receive V_VAR directly on the light.
        };
    }

    private function rows(int $id): \Illuminate\Database\Query\Builder
    {
        return DB::table('ll_parameter_sync')->where('config_id', $id);
    }

    public function states(int $id): array
    {
        return $this->rows($id)->get()->keyBy('parameter')->all();
    }

    public function importSettings(Sensor $sensor): void
    {
        $config = LaraLightConfig::where('relay_id', $sensor->id)->firstOrFail();
        $child = (int) $sensor->sensor_address;
        if ($this->child($child, 0) === $child) {
            throw ValidationException::withMessages(['import' => 'Lecture disponible uniquement sur les sorties UltiLight 10 à 13 et 20 à 23.']);
        }

        // Hold imminent scheduled writes while the read request is outstanding.
        $this->rows($config->id)->where('retry_at', '<', now()->addSeconds(15))
            ->update(['retry_at' => now()->addSeconds(15)]);
        $values = $this->readSnapshot($sensor);
        DB::transaction(function () use ($config, $values) {
            $current = LaraLightConfig::whereKey($config->id)->lockForUpdate()->firstOrFail();
            if ($current->only(self::FIELDS) !== $config->only(self::FIELDS)) {
                throw ValidationException::withMessages(['import' => 'Les réglages ont changé pendant la lecture. Relancez la récupération.']);
            }
            $current->forceFill($values)->saveOrFail();
            foreach ($values as $field => $value) {
                DB::table('ll_parameter_sync')->updateOrInsert(
                    ['config_id' => $current->id, 'parameter' => $field],
                    ['desired' => $value, 'reported' => $value, 'status' => 'synced',
                        'attempts' => 0, 'acknowledged' => false, 'retry_at' => null]
                );
            }
        });
    }

    private function readSnapshot(Sensor $sensor): array
    {
        // UltiLight 2.2 returns one correlated snapshot, never four cached reports.
        $token = strtoupper(bin2hex(random_bytes(6)));
        $message = new MSMessage();
        $message->req($sensor->node_address, $sensor->sensor_address, 'V_TEXT', 1);
        $message->setMessage('R'.$token);
        $after = DB::table('messages')->max('id') ?? 0;
        $responses = DB::table('messages')->where('id', '>', $after)
            ->where('node_address', $sensor->node_address)->where('sensor_address', $sensor->sensor_address)
            ->where('command', 1)->where('ack', 0)->where('type', 47)
            ->where('value', 'like', 'S'.$token.'%')->orderByDesc('id');

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            try {
                MqttSender::sendMessage($message);
            } catch (\Exception $error) {
                report($error);
                throw ValidationException::withMessages(['import' => 'Impossible de contacter le serveur MQTT.']);
            }
            for ($poll = 0; $poll < 8; $poll++) {
                usleep(200000);
                $reply = $responses->value('value');
                if (!$reply || !preg_match('/^S'.$token.'([A-F0-9]{8})$/D', $reply, $match)) {
                    continue;
                }
                $values = array_map('hexdec', str_split($match[1], 2));
                if ($values[1] > $values[2] || $values[2] > 100 || $values[3] > 1) {
                    throw ValidationException::withMessages(['import' => 'Valeurs incohérentes reçues du module. Aucun réglage modifié.']);
                }
                return array_combine(self::FIELDS, $values);
            }
        }
        throw ValidationException::withMessages(['import' => 'Aucune réponse du module. Vérifiez la connexion MQTT et le firmware UltiLight 2.2 ou ultérieur.']);
    }

    public function force(int $sensorId): void
    {
        $id = DB::transaction(function () use ($sensorId) {
            $config = LaraLightConfig::where('relay_id', $sensorId)->lockForUpdate()->firstOrFail();
            if ($config->level_min > $config->level_max || $config->level_max > 100 || $config->dimmer_delay > 255) {
                throw ValidationException::withMessages([
                    'sync' => 'Corrigez et enregistrez les limites du variateur avant de synchroniser.',
                ]);
            }
            $this->prepare($config, force: true);

            return $config->id;
        });

        $this->sendDue($id);
    }

    public function prepare(LaraLightConfig $config, bool $force = false): void
    {
        $states = $force ? [] : $this->states($config->id);
        foreach (self::FIELDS as $field) {
            $desired = (int) $config->$field;
            $state = $states[$field] ?? null;
            if ($state && (int) $state->desired === $desired && ($state->status === 'synced' || $state->retry_at !== null)) {
                continue;
            }

            DB::table('ll_parameter_sync')->updateOrInsert(
                ['config_id' => $config->id, 'parameter' => $field],
                ['desired' => $desired, 'status' => 'pending', 'attempts' => 0,
                    'acknowledged' => false, 'retry_at' => now()]
            );
        }
    }

    public function sendDue(?int $configId = null): void
    {
        if (config('plugins.preview') || !Plugin::isEnabled(LaraLightPlugin::ID)) {
            return;
        }

        $ids = DB::table('ll_parameter_sync')->where('retry_at', '<=', now())
            ->when($configId, fn ($query) => $query->where('config_id', $configId))
            ->distinct()->pluck('config_id');
        foreach (LaraLightConfig::with('sensor')->whereKey($ids)->get() as $config) {
            $sensor = $config->sensor;
            if (!$sensor || $sensor->device_type !== LaraLightPlugin::TYPE) {
                continue;
            }
            $states = $this->states($config->id);
            foreach (self::FIELDS as $index => $field) {
                $state = $states[$field] ?? null;
                if (!$state?->retry_at || $state->retry_at > now()->toDateTimeString()) {
                    continue;
                }

                // Claim before publishing so an immediate response is never overwritten.
                $due = $this->rows($config->id)->where('parameter', $field)
                    ->where('desired', $state->desired)->where('attempts', $state->attempts)
                    ->where('retry_at', '<=', now());
                if ($state->attempts >= self::ATTEMPTS) {
                    $due->update(['retry_at' => null, 'status' => $state->status === 'mismatch' ? 'mismatch' : 'timeout']);
                    continue;
                }
                if (!$due->update(['attempts' => $state->attempts + 1, 'retry_at' => now()->addMinute()])) {
                    continue;
                }

                $message = new MSMessage();
                $message->set($sensor->node_address, $this->child($sensor->sensor_address, $index), 'V_VAR'.($index + 1), 1);
                $message->setMessage((string) $state->desired);
                try {
                    MqttSender::sendMessage($message);
                } catch (\Exception $error) {
                    report($error);
                }
            }
        }
    }

    public function receive(MSMessageEvent $event): void
    {
        $index = (int) $event->type - 24;
        $child = (int) $event->sensor_adress;
        $value = (string) $event->valeur;
        if (!isset(self::FIELDS[$index]) || !preg_match('/^[0-9]{1,3}$/D', $value)
            || (int) $value > self::LIMITS[$index]) {
            return;
        }

        $light = match (true) {
            $child >= 30 && $child <= 45 => 10 + intdiv($child - 30, 4),
            $child >= 60 && $child <= 75 => 20 + intdiv($child - 60, 4),
            default => $child,
        };
        if ($this->child($light, $index) !== $child || in_array($child, [50, 51], true)) {
            return;
        }

        $sensor = Sensor::where('node_address', $event->node_address)->where('sensor_address', $light)
            ->where('device_type', LaraLightPlugin::TYPE)->first();
        if (!$sensor) {
            return;
        }
        $field = self::FIELDS[$index];
        $value = (int) $value;
        DB::transaction(function () use ($sensor, $field, $value, $event, $index) {
            $config = LaraLightConfig::where('relay_id', $sensor->id)->lockForUpdate()->first();
            if (!$config) {
                return;
            }
            $query = $this->rows($config->id)->where('parameter', $field);
            $state = $query->lockForUpdate()->first();
            $desired = (int) $config->$field;
            if ($desired < 0 || $desired > self::LIMITS[$index]) {
                return; // A legacy out-of-range setting must be corrected before syncing.
            }
            if ((int) $event->ack === 1) {
                // MySensors echo proves delivery only, never application.
                if ($state && $state->attempts && $desired === $value && (int) $state->desired === $value) {
                    $query->update(['acknowledged' => true]);
                }
                return;
            }

            $matches = $desired === $value;
            DB::table('ll_parameter_sync')->updateOrInsert(
                ['config_id' => $config->id, 'parameter' => $field],
                ['desired' => $desired, 'reported' => $value, 'status' => $matches ? 'synced' : 'mismatch',
                    'retry_at' => $matches ? null : $state?->retry_at]
            );
        });
    }
}
