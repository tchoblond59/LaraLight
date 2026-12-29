<?php

namespace Tchoblond59\LaraLight;

use LaraHome\Contracts\Data\PluginDefinition;
use LaraHome\Contracts\Data\WidgetDefinition;
use LaraHome\Contracts\Plugins\ProvidesSettings;
use LaraHome\Contracts\Messages\MessageDescription;
use LaraHome\Contracts\Messages\MessageFrame;
use LaraHome\Contracts\Messages\MessageMatch;
use LaraHome\Contracts\Messages\Severity;
use LaraHome\Contracts\Plugins\ProvidesMessageDescriptions;
use LaraHome\Contracts\Plugins\ProvidesMessageHandlers;
use LaraHome\Contracts\Widgets\ProvidesWidgets;

final class LaraLightPlugin implements ProvidesMessageDescriptions, ProvidesWidgets, ProvidesSettings, ProvidesMessageHandlers, \LaraHome\Contracts\Plugins\ProvidesScheduledTasks
{
    public const ID = 'tchoblond59/laralight';
    public const TYPE = self::ID.':light';

    public const DIAGNOSTIC = self::ID.':ultilight';

    public function definition(): PluginDefinition
    {
        return new PluginDefinition(self::ID, 'LaraLight', 'Éclairage MySensors');
    }

    public function devices(): array
    {
        return ['light' => Dimmer::class, 'ultilight' => UltiLightDiagnostic::class];
    }

    public function widgets(): array
    {
        return [
            new WidgetDefinition('light', 'Éclairage', 'dimmer', stateKey: 'level'),
            new WidgetDefinition('ultilight', 'Diagnostic UltiLight', 'ultilight', stateKey: 'errors'),
        ];
    }

    public function settingsRoutes(): array
    {
        return [
            'light' => 'settings.'.self::TYPE,
            'ultilight' => 'settings.'.self::DIAGNOSTIC,
        ];
    }

    public function messageHandlers(): array
    {
        return [EventListener\LaraLightEventListener::class];
    }

    public function scheduledTasks(): array
    {
        return ['laralight:auto_switch_off' => '* * * * *', 'laralight:sync' => '* * * * *'];
    }

    public function describeMessage(MessageFrame $frame): ?MessageDescription
    {
        if ($description = DimmerProtocol::describe($frame)) {
            return $description;
        }

        if ($frame->command !== 1) {
            return null;
        }

        $address = UltiLightReport::address($frame->child);
        if ($address && in_array($frame->deviceType, [null, self::DIAGNOSTIC], true)
            && ($telemetry = UltiLightTelemetry::decode($frame->type, $frame->value))) {
            return new MessageDescription(
                "UltiLight · $address · ".UltiLightTelemetry::summary($telemetry),
                $frame->deviceType === self::DIAGNOSTIC ? MessageMatch::AssociatedSensor : MessageMatch::Signature,
                'activity',
                isset($telemetry['code']) ? Severity::Error : Severity::Info,
            );
        }

        if ($frame->type === 47 && $address) {
            $report = UltiLightReport::parse($frame->value);
            if (!$report || !in_array($frame->deviceType, [null, self::DIAGNOSTIC], true)) {
                return null;
            }

            return new MessageDescription(
                sprintf('UltiLight · Variateur %d (%s) · %s · %d erreur%s au total',
                    $frame->child - 49, $address, $report->detail(), $report->errors, $report->errors === 1 ? '' : 's'),
                $frame->deviceType === self::DIAGNOSTIC ? MessageMatch::AssociatedSensor : MessageMatch::Signature,
                'activity',
                $report->code === null ? Severity::Info : Severity::Error,
            );
        }

        if ($frame->deviceType !== self::TYPE) {
            return null;
        }

        $title = match ($frame->type) {
            2 => match ($frame->value) {
                '0' => 'Éclairage éteint',
                '1' => 'Éclairage allumé',
                default => null,
            },
            3 => preg_match('/^(?:[0-9]{1,2}|100)$/D', $frame->value) ? "Luminosité à {$frame->value} %" : null,
            default => null,
        };

        return $title === null ? null : new MessageDescription(
            ($frame->ack ? 'ACK reçu · ' : '').$title,
            MessageMatch::AssociatedSensor,
            'lightbulb',
        );
    }
}
