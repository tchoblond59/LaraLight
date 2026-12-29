<?php

namespace PluginTests;

use LaraHome\Contracts\Events\IlluminanceChanged;
use LaraHome\Contracts\Events\MotionDetected;
use LaraHome\Contracts\Events\PresenceChanged;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Tchoblond59\LaraLight\Events\LaraLightEvent;
use Tchoblond59\LaraLight\Models\LaraLight;
use Tchoblond59\LaraLight\Models\LaraLightConfig;

class PluginTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function light(?int $minutes = null, int $address = 1): LaraLight
    {
        $sensor = $this->sensor(\Tchoblond59\LaraLight\LaraLightPlugin::TYPE, $address);
        $config = new LaraLightConfig();
        $config->forceFill(['relay_id' => $sensor->id, 'mode' => 'auto', 'state' => 1, 'delay' => 30,
            'on_since' => $minutes === null ? null : Carbon::now()->subMinutes($minutes)]);
        $config->save();
        return LaraLight::findOrFail($sensor->id);
    }

    public function testLevelAndForcedStatusKeepMqttProtocolAndUpdateState(): void
    {
        Event::fake([LaraLightEvent::class]);
        $light = $this->light();
        $this->expectPublications([
            ['plugin-tests/42/1/1/1/3', '50'],
            ['plugin-tests/42/1/1/1/2', '1'],
        ]);
        $light->setLevel(50);
        $this->assertSame(50, (int) $light->config->fresh()->state);
        $this->assertInstanceOf(Carbon::class, $light->config->on_since);
        $light->setLevel(1, true);
        $this->assertSame(1, (int) $light->config->fresh()->state);
        Event::assertDispatchedTimes(LaraLightEvent::class, 2);
    }

    public function testAutoOffOnlySwitchesExpiredLights(): void
    {
        Event::fake([LaraLightEvent::class]);
        Carbon::setTestNow(Carbon::parse('2026-10-22 12:00:00'));
        $expired = $this->light(31, 1);
        $recent = $this->light(29, 2);
        $unknown = $this->light(null, 3);
        $this->expectPublications([['plugin-tests/42/1/1/1/3', '0']]);
        $this->artisan('laralight:auto_switch_off')->assertExitCode(0);
        $this->assertSame(0, (int) $expired->config->state);
        $this->assertSame(1, (int) $recent->config->state);
        $this->assertSame(1, (int) $unknown->config->state);
    }

    public function testNativeDashboardControlsLevelAndMode(): void
    {
        $light = $this->light();
        $light->device_type = \Tchoblond59\LaraLight\LaraLightPlugin::TYPE;
        $light->save();
        $widget = $this->widget($light);
        $url = "/dashboard/$widget->dashboard_id/widget/$widget->id/action";
        $this->expectPublications([['plugin-tests/42/1/1/1/3', '65']]);
        $this->postJson($url, ['action' => 'mode', 'mode' => 'invalid'])->assertUnprocessable();
        $this->postJson($url, ['action' => 'mode', 'mode' => 'time'])->assertJsonPath('status', 'confirmed');
        $this->postJson($url, ['action' => 'level', 'value' => 65])->assertJsonPath('status', 'sent');
        $device = app(\App\Devices\DeviceRegistry::class)->resolve($light);
        $this->assertSame(['level' => 65, 'mode' => 'time'], $device->state()->state);
        app(\App\Plugins\PluginManager::class)->discover();
        $this->postJson($url, ['action' => 'level', 'value' => 20])->assertForbidden();
        $this->postJson('/LaraLight/action/setLevel', ['id' => $widget->id, 'sensor_id' => $light->id, 'level' => 20])->assertForbidden();
    }

    public function testLuxUsesLatestReadingIncludingZero(): void
    {
        $config = $this->light()->config;
        $config->light_sensor_id = $this->sensor(\Tchoblond59\LaraLight\LaraLightPlugin::TYPE, 2)->id;
        foreach (['45', '0'] as $value) {
            \Illuminate\Support\Facades\DB::table('messages')->insert([
                'node_address' => 42, 'sensor_address' => 2, 'command' => 1, 'type' => 37,
                'ack' => 0, 'value' => $value, 'created_at' => now(),
            ]);
            $this->assertTrue($config->loadLightSensorValue());
            $this->assertSame((float) $value, $config->getLux());
        }
    }

    public function testAnonymousRequestIsRedirectedToLogin(): void
    {
        $this->post('/LaraLight/action/setLevel')->assertRedirect('/login');
    }

    public function testInvalidLevelCannotBeSentToHardware(): void
    {
        $light = $this->light();
        $widget = $this->widget($light);
        $this->postJson('/LaraLight/action/setLevel', ['id' => $widget->id, 'sensor_id' => $light->id, 'level' => '500'])
            ->assertStatus(422);
    }

    public function testPresenceHoldsUntilLastDepartureAndRespectsLux(): void
    {
        Carbon::setTestNow('2026-12-29 12:00:00');
        $light = $this->light();
        $first = $this->sensor('example/radar:presence', 2);
        $second = $this->sensor('example/radar:presence', 3);
        $config = $light->config;
        $config->forceFill(['pir_sensor_id' => $first->id, 'state' => 0,
            'light_sensor_id' => $first->id, 'lux_limit' => 20])->save();
        $config->extraDetectors()->attach($second);
        $this->expectPublications([
            ['plugin-tests/42/1/1/1/3', '100'],
            ['plugin-tests/42/1/1/1/3', '0'],
        ]);
        event(new IlluminanceChanged($first->id, 45));
        event(new PresenceChanged($first->id, true));
        self::assertSame(0, (int) $config->fresh()->state);
        event(new PresenceChanged($first->id, false));
        event(new IlluminanceChanged($first->id, 0));
        event(new PresenceChanged($first->id, true));
        event(new PresenceChanged($second->id, true));
        event(new PresenceChanged($first->id, false));
        Carbon::setTestNow(now()->addHour());
        $this->artisan('laralight:auto_switch_off')->assertSuccessful();
        self::assertSame(100, (int) $config->fresh()->state);
        event(new PresenceChanged($second->id, false));
        Carbon::setTestNow(now()->addMinutes(29));
        event(new PresenceChanged($second->id, false));
        $this->artisan('laralight:auto_switch_off')->assertSuccessful();
        self::assertSame(100, (int) $config->fresh()->state);
        Carbon::setTestNow(now()->addMinute());
        $this->artisan('laralight:auto_switch_off')->assertSuccessful();
        self::assertSame(0, (int) $config->fresh()->state);
    }

    public function testMySensorsPulsesAndExternalMotionShareTheTimer(): void
    {
        Carbon::setTestNow('2026-12-29 12:00:00');
        $light = $this->light();
        $pir = $this->sensor('example/pir:motion', 2);
        $light->config->forceFill(['pir_sensor_id' => $pir->id, 'state' => 0])->save();
        $this->expectPublications([['plugin-tests/42/1/1/1/3', '100']]);
        $message = new \App\Mqtt\MSMessage();
        $message->fromScratch(42, 2, 1, 0, 16);
        $message->setMessage(1);
        event(new \App\Events\MSMessageEvent($message));
        self::assertSame(100, (int) $light->config->fresh()->state);
        Carbon::setTestNow(now()->addMinutes(20));
        event(new MotionDetected($pir->id));
        self::assertTrue($light->config->fresh()->on_since->equalTo(now()));
        config(['plugins.preview' => true]);
        event(new PresenceChanged($pir->id, true));
        $this->assertDatabaseCount('ll_observations', 0);
    }

    public function testDetectorFormValidatesAndKeepsPrimaryAndExtraSources(): void
    {
        $sensor = $this->sensor(\Tchoblond59\LaraLight\LaraLightPlugin::TYPE);
        $widget = $this->widget($sensor);
        $a = $this->sensor('example/pir:motion', 2);
        $b = $this->sensor('example/radar:presence', 3);
        $input = ['relay_id' => $sensor->id, 'mode' => 'auto', 'delay' => 3, 'lux_limit' => 20];
        $this->post('/LaraLight/config/create', $input + ['detectors' => [$a->id, $a->id]])
            ->assertSessionHasErrors('detectors.0');
        $this->assertDatabaseCount('ll_configs', 0);
        $this->post('/LaraLight/config/create', $input + ['detectors' => [$a->id, $b->id]])
            ->assertSessionHasNoErrors();
        $this->get('/LaraLight/widget/'.$widget->id)->assertOk()
            ->assertViewHas('page', fn ($page) => $page['props']['detectors'] === [$a->id, $b->id]);
        $this->assertDatabaseHas('ll_configs', ['pir_sensor_id' => $a->id]);
        $this->assertDatabaseHas('ll_extra_detectors', ['sensor_id' => $b->id]);
    }

    public function testManualModeAndDisabledPluginNeverTriggerHardware(): void
    {
        $light = $this->light();
        $source = $this->sensor('example/radar:presence', 2);
        $light->config->forceFill(['pir_sensor_id' => $source->id, 'state' => 0, 'mode' => 'manual'])->save();
        event(new PresenceChanged($source->id, true));
        $light->config->forceFill(['mode' => 'auto'])->save();
        \App\Plugin::create(['composer_name' => 'tchoblond59/laralight', 'enable' => false]);
        event(new MotionDetected($source->id));
        self::assertSame(0, (int) $light->config->fresh()->state);
    }

    public function testFrameDescriptionRequiresASetMessage(): void
    {
        $plugin = new \Tchoblond59\LaraLight\LaraLightPlugin();
        $frame = fn (int $command) => new \LaraHome\Contracts\Messages\MessageFrame(
            1, 2, $command, 3, 0, '75', $plugin::TYPE
        );
        self::assertSame('Luminosité à 75 %', $plugin->describeMessage($frame(1))?->title);
        self::assertNull($plugin->describeMessage($frame(2)));
    }
}
