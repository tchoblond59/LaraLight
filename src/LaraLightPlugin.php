<?php

namespace Tchoblond59\LaraLight;

use LaraHome\Contracts\Data\PluginDefinition;
use LaraHome\Contracts\Data\WidgetDefinition;
use LaraHome\Contracts\Plugins\ProvidesSettings;
use LaraHome\Contracts\Plugins\ProvidesMessageHandlers;
use LaraHome\Contracts\Widgets\ProvidesWidgets;

final class LaraLightPlugin implements ProvidesWidgets, ProvidesSettings, ProvidesMessageHandlers, \LaraHome\Contracts\Plugins\ProvidesScheduledTasks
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
}
