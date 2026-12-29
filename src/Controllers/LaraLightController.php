<?php

namespace Tchoblond59\LaraLight\Controllers;

use App\Command;
use Tchoblond59\LaraLight\DimmerSync;
use App\Http\Controllers\Controller;

use App\ScheduledMSCommands;
use App\Widget;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Sensor;
use App\Mqtt\MSMessage;
use App\Mqtt\MqttSender;
use App\Message;
use App\MSCommand;
use Tchoblond59\LaraLight\Events\LaraLightEvent;
use Tchoblond59\LaraLight\Models\LaraLight;
use Tchoblond59\LaraLight\Models\LaraLightCommand;
use Tchoblond59\LaraLight\Models\LaraLightConfig;
use Tchoblond59\LaraLight\Models\LaraLightMode;
use Tchoblond59\LaraLight\Models\Period;
use Tchoblond59\LaraLight\Models\PeriodLevel;

class LaraLightController extends Controller
{
    private function authorizedWidget(int $id): Widget
    {
        $widget = Widget::with(['sensor', 'dashboard'])->findOrFail($id);
        $this->authorize('show', $widget->dashboard);
        abort_unless(\App\Plugin::isEnabled(\Tchoblond59\LaraLight\LaraLightPlugin::ID), 403);
        $sensor = $widget->sensor;
        $devices = app(\App\Devices\DeviceRegistry::class);
        abort_unless($devices->supports($sensor->device_type)
            && $devices->type($sensor->device_type) === \Tchoblond59\LaraLight\LaraLightPlugin::TYPE, 404);

        return $widget;
    }

    public function importSettings(int $id, DimmerSync $sync)
    {
        abort_if(config('plugins.preview'), 403);
        $widget = $this->authorizedWidget($id);
        $sync->importSettings($widget->sensor);

        return redirect()->route('settings.'.\Tchoblond59\LaraLight\LaraLightPlugin::TYPE, ['id' => $widget->id]);
    }

    public function forceSync(int $id, DimmerSync $sync)
    {
        abort_if(config('plugins.preview'), 403);
        $widget = $this->authorizedWidget($id);
        $sync->force($widget->sensor_id);

        return redirect()->route('settings.'.\Tchoblond59\LaraLight\LaraLightPlugin::TYPE, ['id' => $widget->id]);
    }

    public function show(int $id)
    {
        $widget = $this->authorizedWidget($id);

        return \Inertia\Inertia::render('tchoblond59/laralight::Settings', $this->light($widget->sensor) + [
            'kind' => 'light',
            'widget' => $widget->only('id', 'sensor_id', 'name', 'dashboard_id'),
        ]);
    }

    private function light(Sensor $sensor): array
    {
        $config = LaraLightConfig::firstWhere('relay_id', $sensor->id);

        return [
            'config' => $config,
            'sync' => fn () => $config ? app(DimmerSync::class)->states($config->id) : [],
            'detectors' => fn () => $config?->detectorIds() ?? [],
            'sensors' => fn () => Sensor::orderBy('name')->get(['id', 'name']),
            'periods' => fn () => \Illuminate\Support\Facades\DB::table('ll_periods_levels')->get(['id', 'from', 'to', 'light_level']),
            'assigned' => fn () => $config ? \Illuminate\Support\Facades\DB::table('ll_periods_configs')->where('configuration_id', $config->id)
                ->pluck('ll_periods_levels_id') : [],
        ];
    }

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function createPeriod(Request $request)
    {
        $this->validate($request, [
            'from' => "required",
            'to' => "required",
            'light_level' => 'required|integer|between:0,100',
        ]);

        $period = new Period();
        $period->from = $request->from;
        $period->to = $request->to;
        $period->light_level = $request->light_level;
        $period->save();

        return redirect()->back();
    }

    public function assignPeriod(Request $request)
    {
        $data = $request->validate([
            'relay_id' => 'required|integer|exists:sensors,id',
            'widget_id' => 'sometimes|integer',
            'period' => 'required|integer|exists:ll_periods_levels,id',
            'assigned' => 'sometimes|boolean',
        ]);

        $widget = Widget::with('dashboard')->where('sensor_id', $data['relay_id'])
            ->when(isset($data['widget_id']), fn ($query) => $query->whereKey($data['widget_id']))
            ->get()->first(fn ($widget) => $request->user()->can('show', $widget->dashboard));
        abort_unless($widget, 403);

        $config = LaraLightConfig::where('relay_id', $widget->sensor_id)->firstOrFail();
        if ($request->boolean('assigned', true)) {
            $config->periods()->syncWithoutDetaching([$data['period']]);
        } else {
            $config->periods()->detach($data['period']);
        }

        return redirect()->route('settings.'.\Tchoblond59\LaraLight\LaraLightPlugin::TYPE, ['id' => $widget->id]);
    }

    private function saveConfiguration(Request $request, LaraLightConfig $config): void
    {
        $request->validate([
            'pir_sensor' => 'nullable|integer|exists:sensors,id',
            'detectors' => 'nullable|array',
            'detectors.*' => 'required|integer|distinct|exists:sensors,id',
            'lux_sensor' => 'nullable|integer|exists:sensors,id',
        ]);
        $ids = $request->input('detectors') ?? ($request->filled('pir_sensor') ? [$request->integer('pir_sensor')] : []);
        $config->pir_sensor_id = array_shift($ids);
        $config->light_sensor_id = $request->filled('lux_sensor') ? $request->integer('lux_sensor') : null;
        \Illuminate\Support\Facades\DB::transaction(function () use ($config, $ids) {
            $config->saveOrFail();
            $config->extraDetectors()->sync($ids);
            // Initial setup contains no dimmer fields. Never push unseen defaults to EEPROM.
            if (!$config->wasRecentlyCreated && !config('plugins.preview')) {
                app(DimmerSync::class)->prepare($config->refresh());
            }
        });
    }

    public function createConfig(Request $request)
    {
        $this->validate($request, [
            'relay_id' => "required|exists:sensors,id",
            'mode' => 'required|in:auto,manual,time',
            'delay' => 'required|integer|min:0',
            'lux_limit' => 'required|integer|min:0',
        ]);

        $light = new LaraLightConfig();
        $light->mode = $request->mode;
        $light->delay = $request->delay;
        $light->lux_limit = $request->lux_limit;
        $light->relay_id = $request->relay_id;
        $this->saveConfiguration($request, $light);
        return redirect()->back();
    }

    public function setLevel(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|exists:widgets',
            'sensor_id' => 'required|exists:sensors,id',
            'level' => 'required|numeric|min:0|max:100',
        ]);
        $widget = Widget::findOrFail($request->id);
        $sensor = LaraLight::findOrFail($widget->sensor_id);
        if($request->has('force') && $request->force == true)
            $sensor->setLevel($request->level, true);
        else
            $sensor->setLevel($request->level);

        return json_encode($request->all());
    }

    public function postConfiguration($id, Request $request)
    {
        $this->validate($request, [
            'mode' => 'required|in:auto,manual,time',
            'lux_limit' => 'required|integer|min:0',
            'delay' => 'required|integer|min:0',
            'level_min' => 'required|integer|between:0,100|lte:level_max',
            'level_max' => 'required|integer|between:0,100',
            'dimmer_delay' => 'required|integer|between:0,255',
        ], [
            'level_min.lte' => 'Le minimum ne peut pas dépasser le maximum.',
            'dimmer_delay.between' => 'La transition doit durer entre 0 et 255 secondes.',
        ]);
        $widget = Widget::findOrFail($id);
        $sensor = $widget->sensor;
        $config = LaraLightConfig::where('relay_id', $sensor->id)->firstOrFail();
        $config->mode = $request->mode;
        $config->lux_limit = $request->lux_limit;
        $config->delay = $request->delay;
        $config->level_min = $request->level_min;
        $config->level_max = $request->level_max;
        $config->dimmer_delay = $request->dimmer_delay;
        $config->enable_delay = $request->boolean('enable_delay');
        $this->saveConfiguration($request, $config);
        $event = new LaraLightEvent($sensor, $config->state, $config);
        event($event);
        app(DimmerSync::class)->sendDue($config->id);
        return redirect()->route('settings.'.\Tchoblond59\LaraLight\LaraLightPlugin::TYPE, ['id' => $widget->id]);
    }

    public function updateMode(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|exists:widgets',
            'sensor_id' => 'required|exists:sensors,id',
        ]);
        $widget = Widget::findOrFail($request->id);
        $sensor = LaraLight::findOrFail($widget->sensor_id);
        $config = $sensor->config;
        if($config->mode == LaraLightMode::Auto)
            $config->mode = LaraLightMode::Manual;
        else if($config->mode == LaraLightMode::Manual)
            $config->mode = LaraLightMode::TimeOnly;
        else if($config->mode == LaraLightMode::TimeOnly)
            $config->mode = LaraLightMode::Auto;
        $config->save();
        $event = new LaraLightEvent($sensor, $config->state, $config);
        event($event);
        return json_encode('ok');
    }

    public function createCommand(Request $request)
    {
        $this->validate($request, [
            'sensor' => 'required|exists:sensors,id',
            'type' => 'required|in:SET_LEVEL,SWITCH_ON_ALL,SWITCH_OFF_ALL',
            'value' => 'required_if:type,SET_LEVEL|nullable|integer|between:0,100',
            'name' => 'required|string',
        ]);

        $ll_command = LaraLightCommand::create([
            'type' => $request->type,
            'sensor_id' => $request->sensor,
            'value' => $request->value,
        ]);
        Command::create([
            'name' => $request->name,
            'commandable_type' => '\Tchoblond59\LaraLight\Models\LaraLightCommand',
            'commandable_id' => $ll_command->id,
        ]);
        return redirect()->back();
    }
}
