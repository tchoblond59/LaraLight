<?php

namespace PluginTests;

use App\Mqtt\MySensorsReceiver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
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

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    private function sequence(array $expected, array $replies): void
    {
        $this->freezeSecond();
        Sleep::fake(true, true);
        $start = now()->getTimestampMs();
        $client = \Mockery::mock(\PhpMqtt\Client\Contracts\MqttClient::class);
        $client->shouldReceive('connect')->times(count($expected));
        $client->shouldReceive('disconnect')->times(count($expected));
        config(['mqtt.topic' => 'plugin-tests']);
        foreach ($expected as [$ms, $path, $value]) {
            $client->shouldReceive('publish')->once()->ordered()
                ->with('plugin-tests/42/'.$path, $value, 0, false)
                ->andReturnUsing(function () use ($start, $ms) {
                    self::assertSame($ms, now()->getTimestampMs() - $start);
                });
        }
        $this->app->instance(\PhpMqtt\Client\Contracts\MqttClient::class, $client);
        Sleep::whenFakingSleep(function () use ($start, $replies) {
            foreach ($replies[now()->getTimestampMs() - $start] ?? [] as [$path, $value]) {
                $this->incoming($path, $value);
            }
        });
    }

    public function testAckAdvancesButOnlyMatchingValueStopsRetries(): void
    {
        $url = $this->setupLight();
        $this->sequence([
            [0, '31/1/1/25', '15'],
            [100, '32/1/1/26', '95'],
            [2100, '30/1/1/24', '3'],
            [2300, '33/1/1/27', '0'],
            [4400, '31/1/1/25', '15'],
            [8400, '31/1/1/25', '15'],
        ], [
            100 => [['31/1/1/25', '15']],
            200 => [['31/1/0/24', '15'], ['31/1/0/25', '101']],
            2200 => [['32/1/0/26', '95']], // A late response cannot release the current field.
            2300 => [['30/1/0/24', '3']],
            2400 => [['33/1/0/27', '0']],
        ]);
        $this->post($url, $this->settings())->assertRedirect();
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'acknowledged' => 1,
            'reported' => null, 'status' => 'timeout', 'attempts' => 3, 'retry_at' => null]);
        $this->artisan('laralight:sync')->assertSuccessful();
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
        $this->sequence([
            [0, '73/1/1/25', '15'],
            [200, '74/1/1/26', '95'],
            [300, '75/1/1/27', '0'],
        ], [
            100 => [['73/1/1/25', '13']],
            200 => [['73/1/0/25', '12']],
            300 => [['74/1/0/26', '95']],
            400 => [['75/1/0/27', '0'], ['73/1/0/25', '15']],
        ]);
        $this->post($url, $this->settings())->assertRedirect();
        $this->assertDatabaseHas('ll_parameter_sync', ['parameter' => 'level_min', 'acknowledged' => 0,
            'reported' => 15, 'status' => 'synced', 'retry_at' => null]);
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
        $expected = [];
        foreach ([0, 10000, 20000] as $ms) {
            $expected[] = [$ms, '31/1/1/25', '0'];
            $expected[] = [$ms + 2000, '32/1/1/26', '100'];
            $expected[] = [$ms + 4000, '30/1/1/24', '3'];
            $expected[] = [$ms + 6000, '33/1/1/27', '1'];
        }
        $this->sequence($expected, []);
        $this->post($url, $this->settings())->assertRedirect(dirname($url));
        $this->assertEquals($original, DB::table('ll_configs')->first());
        $this->assertSame(4, DB::table('ll_parameter_sync')->where('status', 'timeout')->where('attempts', 3)->count());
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
