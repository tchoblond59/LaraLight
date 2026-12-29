<?php

namespace Tchoblond59\LaraLight;

use LaraHome\Contracts\Messages\MessageDescription;
use LaraHome\Contracts\Messages\MessageFrame;
use LaraHome\Contracts\Messages\MessageMatch;

final class DimmerProtocol
{
    // MySensors V_VAR1..4, in firmware order.
    public const FIELDS = ['dimmer_delay', 'level_min', 'level_max', 'enable_delay'];
    public const LIMITS = [255, 100, 100, 1];

    public static function child(int $light, int $index): int
    {
        return match (true) {
            $light >= 10 && $light <= 13 => 30 + 4 * ($light - 10) + $index,
            $light >= 20 && $light <= 23 => 60 + 4 * ($light - 20) + $index,
            default => $light,
        };
    }

    public static function light(int $child, int $index, string $value, bool $allowDirect = false): ?int
    {
        if (!isset(self::LIMITS[$index]) || !preg_match('/^[0-9]{1,3}$/D', $value)
            || (int) $value > self::LIMITS[$index] || UltiLightReport::address($child)) {
            return null;
        }
        $light = match (true) {
            $child >= 30 && $child <= 45 => 10 + intdiv($child - 30, 4),
            $child >= 60 && $child <= 75 => 20 + intdiv($child - 60, 4),
            default => $child,
        };

        return ($allowDirect && $light === $child) || self::child($light, $index) === $child ? $light : null;
    }

    public static function snapshot(string $payload): ?array
    {
        if (!preg_match('/^S[A-F0-9]{12}([A-F0-9]{8})$/D', $payload, $match)) {
            return null;
        }
        $values = array_map('hexdec', str_split($match[1], 2));
        if ($values[1] > $values[2] || $values[2] > 100 || $values[3] > 1) {
            return null;
        }

        return array_combine(self::FIELDS, $values);
    }

    public static function describe(MessageFrame $frame): ?MessageDescription
    {
        if (!in_array($frame->deviceType, [null, LaraLightPlugin::TYPE], true)) {
            return null;
        }
        $light = $frame->child;
        $payload = $frame->value;
        if ($frame->type === 47 && self::child($light, 0) !== $light) {
            if ($frame->command === 2 && preg_match('/^R[A-F0-9]{12}$/D', $payload)) {
                $text = 'Demande de lecture des réglages';
            } elseif ($frame->command === 1 && !$frame->ack && ($settings = self::snapshot($payload))) {
                $text = sprintf('Configuration reçue · Min %d %% · Max %d %% · Transition %d s · Fondu %s',
                    $settings['level_min'], $settings['level_max'], $settings['dimmer_delay'],
                    $settings['enable_delay'] ? 'activé' : 'désactivé');
            } else {
                return null;
            }
        } elseif ($frame->command === 1) {
            $index = $frame->type - 24;
            $light = self::light($frame->child, $index, $payload, allowDirect: $frame->deviceType === LaraLightPlugin::TYPE);
            // Direct legacy addresses are meaningful only on a registered light.
            if ($light === null || ($light === $frame->child && !$frame->deviceType)) {
                return null;
            }
            $value = (int) $payload;
            $text = match ($index) {
                0 => "Durée du fondu · $value s",
                1 => "Intensité minimale · $value %",
                2 => "Intensité maximale · $value %",
                3 => $value ? 'Fondu progressif activé' : 'Fondu progressif désactivé',
            };
        } else {
            return null;
        }

        $prefix = self::child($light, 0) !== $light
            ? sprintf('Variateur %d · Canal %d · ', intdiv($light, 10), $light % 10 + 1)
            : 'Éclairage · ';

        return new MessageDescription(
            $prefix.($frame->ack ? 'ACK reçu · ' : '').$text,
            $frame->deviceType ? MessageMatch::AssociatedSensor : MessageMatch::Signature,
            'lightbulb',
        );
    }
}
