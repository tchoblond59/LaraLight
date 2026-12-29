<?php

declare(strict_types=1);

namespace Tchoblond59\LaraLight;

use App\Sensor;
use App\SensorState;
use Illuminate\Support\Collection;

final class UltiLightTelemetry
{
    /** Strict payloads stay within the 25-byte MySensors radio limit. */
    public static function decode(int $type, string $value): ?array
    {
        if ($type === 27 && preg_match('/^H([0-9A-F]{2})$/D', $value, $match)) {
            $code = hexdec($match[1]) ?: null;

            return ['heartbeat' => true, 'code' => $code, 'detail' => self::heartbeatLabel($code)];
        }
        if ($type === 24 && preg_match('/\AD([A-F0-9]{8})([A-F0-9]{8})([A-F0-9]{2})([A-F0-9]{4})\z/', $value, $m)) {
            $age = hexdec($m[4]);
            $code = hexdec($m[3]);

            return [
                'errors' => hexdec($m[1]), 'incidents' => hexdec($m[2]),
                'code' => $code ?: null, 'ackAge' => $age === 65535 ? null : $age,
                'detail' => $code ? UltiLightReport::errorLabel($code) : 'Communication I²C active',
            ];
        }
        if ($type === 25 && preg_match('/\AU([A-F0-9]{8})([A-F0-9]{8})([A-F0-9]{2})\z/', $value, $m)) {
            $flags = hexdec($m[3]);
            $causes = [];
            foreach ([1 => 'Mise sous tension', 2 => 'Reset externe', 4 => 'Sous-tension', 8 => 'Watchdog'] as $mask => $name) {
                if ($flags & $mask) {
                    $causes[] = $name;
                }
            }

            return [
                'uptime' => hexdec($m[1]), 'recoveries' => hexdec($m[2]),
                'reset' => $causes ? implode(' + ', $causes) : 'Cause inconnue',
            ];
        }
        if ($type === 26 && preg_match('/\AL[A-F0-9]{16}\z/', $value)) {
            $levels = [];
            foreach (str_split(substr($value, 1), 2) as $byte) {
                if ($byte !== 'FF' && hexdec($byte) > 100) {
                    return null;
                }
                $levels[] = $byte === 'FF' ? '—' : (string) hexdec($byte);
            }

            return [
                'targets' => implode(' / ', array_slice($levels, 0, 4)),
                'applied' => implode(' / ', array_slice($levels, 4)),
            ];
        }

        return null;
    }

    private static function heartbeatLabel(?int $code): string
    {
        return $code === null ? 'Communication I²C active' : UltiLightReport::errorLabel($code);
    }

    public static function summary(array $data): string
    {
        if (isset($data['heartbeat'])) {
            return 'Signal de présence · '.$data['detail'];
        }
        if (isset($data['incidents'])) {
            return "{$data['detail']} · Incidents {$data['incidents']} · Erreurs {$data['errors']}";
        }
        if (isset($data['uptime'])) {
            return "Fonctionnement {$data['uptime']} s · Bus rétabli {$data['recoveries']} fois · {$data['reset']}";
        }

        return "Consignes (%) {$data['targets']} · Acquittements (%) {$data['applied']}";
    }

    public static function snapshot(Sensor $sensor, ?Collection $readings, SensorState $legacy): array
    {
        // V_TEXT starts each burst. Never use a previous burst after a downgrade or packet loss.
        $data = [];
        foreach ([24, 25, 26] as $type) {
            $row = SensorState::reading($sensor, $type, $readings);
            if (!$row || $row->message_id <= $legacy->message_id
                || abs($row->received_at->getTimestamp() - $legacy->received_at->getTimestamp()) > 5) {
                continue;
            }
            $data += self::decode($type, $row->value) ?? [];
        }
        if (!isset($data['incidents'])) {
            return [];
        }

        $data['sharedFault'] = false;
        if ($data['code'] !== null) {
            $peer = clone $sensor;
            $peer->sensor_address = (int) $sensor->sensor_address === 50 ? 51 : 50;
            $other = SensorState::reading($peer, 24, $readings);
            $base = SensorState::reading($peer, 47, $readings);
            if ($other && $base && $other->message_id > $base->message_id
                && abs($other->received_at->getTimestamp() - $legacy->received_at->getTimestamp()) <= 10
                && abs($other->received_at->getTimestamp() - $base->received_at->getTimestamp()) <= 5) {
                $data['sharedFault'] = (self::decode(24, $other->value)['code'] ?? null) !== null;
            }
        }

        return $data;
    }
}
