<?php

namespace Tchoblond59\LaraLight;

use LaraHome\Contracts\Data\PluginDefinition;
use LaraHome\Contracts\Data\WidgetDefinition;
use LaraHome\Contracts\Plugins\ProvidesSettings;
use LaraHome\Contracts\Messages\MessageDescription;
use LaraHome\Contracts\Messages\MessageFrame;
use LaraHome\Contracts\Messages\MessageMatch;
use LaraHome\Contracts\Plugins\ProvidesMessageDescriptions;
use LaraHome\Contracts\Plugins\ProvidesMessageHandlers;
use LaraHome\Contracts\Widgets\ProvidesWidgets;

final class LaraLightPlugin implements ProvidesMessageDescriptions, ProvidesWidgets, ProvidesSettings, ProvidesMessageHandlers, \LaraHome\Contracts\Plugins\ProvidesScheduledTasks
{
    public const ID = 'tchoblond59/laralight';
    public const TYPE = self::ID.':light';

    public function definition(): PluginDefinition
    {
        return new PluginDefinition(self::ID, 'LaraLight', 'Éclairage MySensors');
    }

    public function devices(): array
    {
        return ['light' => Dimmer::class];
    }

    public function widgets(): array
    {
        return [new WidgetDefinition('light', 'Éclairage', 'dimmer', stateKey: 'level')];
    }

    public function settingsRoutes(): array
    {
        return ['light' => 'settings.'.self::TYPE];
    }

    public function messageHandlers(): array
    {
        return [EventListener\LaraLightEventListener::class];
    }

    public function scheduledTasks(): array
    {
        return ['laralight:auto_switch_off' => '* * * * *'];
    }

    public function describeMessage(MessageFrame $frame): ?MessageDescription
    {
        if ($frame->command !== 1 || $frame->deviceType !== self::TYPE) {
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
            $title,
            MessageMatch::AssociatedSensor,
            'lightbulb',
        );
    }
}
