<?php

namespace Tchoblond59\LaraLight;

use App\Events\MSMessageEvent;
use App\Mqtt\MSMessage;
use App\Mqtt\MqttSender;
use App\Plugin;
use Illuminate\Validation\ValidationException;
use App\Sensor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Facades\DB;
use Tchoblond59\LaraLight\Models\LaraLightConfig;

final class DimmerSync
{
    private const ATTEMPTS = 3;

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
        if (DimmerProtocol::child($child, 0) === $child) {
            throw ValidationException::withMessages(['import' => 'Lecture disponible uniquement sur les sorties UltiLight 10 à 13 et 20 à 23.']);
        }

        // Hold imminent scheduled writes while the read request is outstanding.
        $this->rows($config->id)->where('retry_at', '<', now()->addSeconds(15))
            ->update(['retry_at' => now()->addSeconds(15)]);
        $values = $this->readSnapshot($sensor);
        DB::transaction(function () use ($config, $values) {
            $current = LaraLightConfig::whereKey($config->id)->lockForUpdate()->firstOrFail();
            if ($current->only(DimmerProtocol::FIELDS) !== $config->only(DimmerProtocol::FIELDS)) {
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
                if (!$reply || !str_starts_with($reply, 'S'.$token)) {
                    continue;
                }
                return DimmerProtocol::snapshot($reply) ?? throw ValidationException::withMessages([
                    'import' => 'Valeurs incohérentes reçues du module. Aucun réglage modifié.',
                ]);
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

        $this->start($id);
    }

    public function prepare(LaraLightConfig $config, bool $force = false): void
    {
        $states = $force ? [] : $this->states($config->id);
        foreach (DimmerProtocol::FIELDS as $field) {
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

    // The response is flushed before the sequence starts. Cron recovers interrupted work.
    public function start(int $configId): void
    {
        app()->terminating(fn () => $this->sendDue($configId));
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

            Cache::lock('laralight:sequence:'.$sensor->node_address, 90)
                ->get(fn () => $this->runSequence($config->id, $sensor));
        }
    }

    private function runSequence(int $id, Sensor $sensor): void
    {
        for ($pass = 0; $pass < self::ATTEMPTS; $pass++) {
            // Re-read before each send: an earlier response may have arrived late.
            foreach (['level_min', 'level_max', 'dimmer_delay', 'enable_delay'] as $field) {
                $query = $this->rows($id)->where('parameter', $field)->where('retry_at', '<=', now());
                $state = $query->first();
                if (!$state) {
                    continue;
                }

                $claim = $query->where('desired', $state->desired)->where('attempts', $state->attempts)
                    ->where('status', $state->status);
                if ($state->attempts >= self::ATTEMPTS) {
                    $this->finish($id, $field);
                    continue;
                }

                $waiting = in_array($state->status, ['mismatch', 'waiting_mismatch'], true)
                    ? 'waiting_mismatch' : 'waiting';
                if (!$claim->update(['attempts' => $state->attempts + 1, 'status' => $waiting])) {
                    continue;
                }

                $index = array_search($field, DimmerProtocol::FIELDS, true);
                $message = new MSMessage();
                $message->set($sensor->node_address, DimmerProtocol::child($sensor->sensor_address, $index), 'V_VAR'.($index + 1), 1);
                $message->setMessage((string) $state->desired);
                try {
                    MqttSender::sendMessage($message);
                    $this->waitForReply($id, $field, $waiting);
                } catch (\Exception $error) {
                    report($error);
                }
                $this->finish($id, $field);
            }

            if (!$this->rows($id)->where('retry_at', '<=', now())->exists()) {
                return;
            }
            if ($pass + 1 < self::ATTEMPTS) {
                Sleep::for(2)->seconds();
            }
        }
    }

    private function waitForReply(int $id, string $field, string $waiting): void
    {
        $deadline = now()->addSeconds(2);
        $query = $this->rows($id)->where('parameter', $field)->where('status', $waiting);
        while (now()->lt($deadline) && $query->exists()) {
            Sleep::for(100)->milliseconds();
        }
    }

    private function finish(int $id, string $field): void
    {
        $query = $this->rows($id)->where('parameter', $field)->whereNotNull('retry_at');
        $state = $query->first();
        if (!$state || !$state->attempts) {
            return;
        }

        $done = $state->attempts >= self::ATTEMPTS;
        $different = in_array($state->status, ['mismatch', 'waiting_mismatch'], true);
        $query->where('attempts', $state->attempts)->where('status', $state->status)->update([
            'status' => $different ? 'mismatch' : ($done ? 'timeout' : 'pending'),
            'retry_at' => $done ? null : $state->retry_at,
        ]);
    }

    public function receive(MSMessageEvent $event): void
    {
        $index = (int) $event->type - 24;
        $child = (int) $event->sensor_adress;
        $value = (string) $event->valeur;
        $light = DimmerProtocol::light($child, $index, $value);
        if ($light === null) {
            return;
        }

        $sensor = Sensor::where('node_address', $event->node_address)->where('sensor_address', $light)
            ->where('device_type', LaraLightPlugin::TYPE)->first();
        if (!$sensor) {
            return;
        }
        $field = DimmerProtocol::FIELDS[$index];
        $value = (int) $value;
        DB::transaction(function () use ($sensor, $field, $value, $event, $index) {
            $config = LaraLightConfig::where('relay_id', $sensor->id)->lockForUpdate()->first();
            if (!$config) {
                return;
            }
            $query = $this->rows($config->id)->where('parameter', $field);
            $state = $query->lockForUpdate()->first();
            $desired = (int) $config->$field;
            if ($desired < 0 || $desired > DimmerProtocol::LIMITS[$index]) {
                return; // A legacy out-of-range setting must be corrected before syncing.
            }
            if ((int) $event->ack === 1) {
                // MySensors echo proves delivery only, never application.
                if ($state && $state->attempts && $desired === $value && (int) $state->desired === $value) {
                    $query->update([
                        'acknowledged' => true,
                        'status' => match ($state->status) {
                            'waiting' => 'pending',
                            'waiting_mismatch' => 'mismatch',
                            default => $state->status,
                        },
                    ]);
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
