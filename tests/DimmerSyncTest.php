<?php

namespace PluginTests;

use App\Mqtt\MySensorsReceiver;
use Illuminate\Support\Facades\DB;
use Tchoblond59\LaraLight\LaraLightPlugin;

final class DimmerSyncTest extends TestCase
{
    private function setupLight(int $child = 10): string
    {
        $sensor = $this->sensor(LaraLightPlugin::TYPE, $child);
        $widget = $this->widget($sensor);
        DB::table('ll_configs')->insert(['mode' => 'manual', 'relay_id' => $sensor->id]);
        config(['mqtt.incoming' => 'incoming']);
        return '/LaraLight/widget/configuration/'.$widget->id;
    }

    private function settings(): array
    {
        return ['mode' => 'manual', 'delay' => 5, 'lux_limit' => 40,
            'level_min' => 15, 'level_max' => 95, 'dimmer_delay' => 3];
    }

    private function incoming(string $path, string $value): void
    {
        $this->assertTrue(app(MySensorsReceiver::class)->receive('incoming/42/'.$path, $value, false));
    }

    public function testEchoIsNotConfirmationAndRetriesStopAfterThreeAttempts(): void
    {
        $url = $this->setupLight();
        $this->expectPublications([
            ['plugin-tests/42/30/1/1/24', '3'],
            ['plugin-tests/42/31/1/1/25', '15'],
            ['plugin-tests/42/32/1/1/26', '95'],
            ['plugin-tests/42/33/1/1/27', '0'],
            ['plugin-tests/42/31/1/1/25', '15'],
            ['plugin-tests/42/31/1/1/25', '15'],
        ]);
        $this->post($url, $this->settings())->assertRedirect();
        $this->incoming('30/1/0/24', '3');
        $this->incoming('31/1/1/25', '15');
        $this->incoming('32/1/0/26', '95');
        $this->incoming('33/1/0/27', '0');
        $this->incoming('31/1/0/24', '15');
        $this->incoming('31/1/0/25', '101');
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'acknowledged' => 1,
            'reported' => null, 'status' => 'pending']);
        for ($i = 0; $i < 4; $i++) {
            $this->travel(61)->seconds();
            $this->artisan('laralight:sync')->assertSuccessful();
        }
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'status' => 'timeout', 'attempts' => 3]);
        $this->incoming('31/1/0/25', '15');
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'status' => 'synced', 'reported' => 15]);
        $this->post($url, $this->settings())->assertRedirect();
    }

    public function testSecondDimmerReportsAndStaleEcho(): void
    {
        $url = $this->setupLight(23);
        $this->incoming('72/1/0/24', '3');
        $this->incoming('73/1/0/25', '13');
        $this->incoming('74/1/0/26', '95');
        $this->incoming('75/1/0/27', '0');
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'reported' => 13, 'status' => 'mismatch']);
        $this->expectPublications([
            ['plugin-tests/42/73/1/1/25', '15'],
            ['plugin-tests/42/74/1/1/26', '95'],
            ['plugin-tests/42/75/1/1/27', '0'],
        ]);
        $this->post($url, $this->settings())->assertRedirect();
        $this->incoming('73/1/1/25', '13');
        $this->incoming('73/1/0/25', '12');
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'reported' => 12,
            'desired' => 15, 'acknowledged' => 0, 'status' => 'mismatch']);
        $this->incoming('73/1/0/25', '15');
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'status' => 'synced', 'retry_at' => null]);
    }

    public function testForceSyncResendsSavedValuesEvenWhenConfirmedAndIgnoresInput(): void
    {
        $url = '/LaraLight/widget/'.basename($this->setupLight()).'/sync';
        $this->incoming('30/1/0/24', '3');
        $this->incoming('31/1/0/25', '0');
        $this->incoming('32/1/0/26', '100');
        $this->incoming('33/1/0/27', '1');
        $this->assertSame(4, DB::table('ll_parameter_sync')->where('status', 'synced')->count());
        $original = DB::table('ll_configs')->first();
        $this->expectPublications([
            ['plugin-tests/42/30/1/1/24', '3'],
            ['plugin-tests/42/31/1/1/25', '0'],
            ['plugin-tests/42/32/1/1/26', '100'],
            ['plugin-tests/42/33/1/1/27', '1'],
        ]);
        $this->post($url, $this->settings())->assertRedirect(dirname($url));
        $this->assertEquals($original, DB::table('ll_configs')->first());
        $this->assertSame(4, DB::table('ll_parameter_sync')->where('status', 'pending')->where('attempts', 1)->count());
        config(['plugins.preview' => true]);
        $this->post($url)->assertForbidden();
        config(['plugins.preview' => false]);
        $this->actingAs(\App\User::factory()->create())->post($url)->assertForbidden();
    }

    private function simulateSnapshot(?string $bytes): void
    {
        config(['mqtt.topic' => 'plugin-tests']);
        $client = \Mockery::mock(\PhpMqtt\Client\Contracts\MqttClient::class);
        $count = $bytes === null ? 3 : 1;
        $client->shouldReceive('connect')->times($count);
        $client->shouldReceive('disconnect')->times($count);
        $client->shouldReceive('publish')->times($count)->withArgs(function ($topic, $payload, $qos, $retain) use ($bytes) {
            $this->assertSame('plugin-tests/42/23/2/1/47', $topic);
            $this->assertMatchesRegularExpression('/^R[A-F0-9]{12}$/', $payload);
            $reply = 'S'.substr($payload, 1);
            $this->incoming('23/1/1/47', $reply.'03146401');
            $this->incoming('22/1/0/47', $reply.'03146401');
            $this->incoming('23/1/0/47', 'S00000000000003146401');
            if ($bytes !== null) {
                $this->incoming('23/1/0/47', $reply.$bytes);
            }
            return true;
        });
        $this->app->instance(\PhpMqtt\Client\Contracts\MqttClient::class, $client);
    }

    public function testReadImportsOnlyTheRequestedSnapshotWithoutWritingToTheModule(): void
    {
        $url = '/LaraLight/widget/'.basename($this->setupLight(23)).'/import';
        $this->simulateSnapshot('FF0C5F00');
        $this->post($url, ['mode' => 'auto'])->assertRedirect(dirname($url));
        $this->assertDatabaseHas('ll_configs', ['mode' => 'manual', 'dimmer_delay' => 255,
            'level_min' => 12, 'level_max' => 95, 'enable_delay' => 0]);
        $this->assertSame(4, DB::table('ll_parameter_sync')->where('status', 'synced')->whereNull('retry_at')->count());
        config(['plugins.preview' => true]);
        $this->post($url)->assertForbidden();
        config(['plugins.preview' => false]);
        $this->actingAs(\App\User::factory()->create())->post($url)->assertForbidden();
    }

    public function testInvalidAndMissingSnapshotsLeaveSettingsUntouched(): void
    {
        $url = '/LaraLight/widget/'.basename($this->setupLight(23)).'/import';
        $original = DB::table('ll_configs')->first();
        foreach (['03640C01', null] as $bytes) {
            $this->simulateSnapshot($bytes);
            $this->postJson($url)->assertUnprocessable()->assertJsonValidationErrors(['import']);
            $this->assertEquals($original, DB::table('ll_configs')->first());
        }
    }

    public function testInvalidSettingsAreRejectedBeforeSending(): void
    {
        $url = $this->setupLight();
        $this->postJson($url, ['level_min' => 99, 'dimmer_delay' => 256] + $this->settings())
            ->assertUnprocessable()->assertJsonValidationErrors(['level_min', 'dimmer_delay']);
        $this->assertDatabaseCount('ll_parameter_sync', 0);
    }
}
