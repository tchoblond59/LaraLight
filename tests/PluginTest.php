<?php

namespace PluginTests;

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
}
