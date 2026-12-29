<?php

namespace PluginTests;

use App\Dashboards\WidgetData;
use App\Mqtt\MySensorsReceiver;
use LaraHome\Contracts\Messages\MessageFrame;
use LaraHome\Contracts\Messages\Severity;
use Tchoblond59\LaraLight\LaraLightPlugin;
use Tchoblond59\LaraLight\UltiLightDiagnostic;
use Tchoblond59\LaraLight\UltiLightTelemetry;

final class TelemetryTest extends TestCase
{
    public function testFirmwareFramesAndMalformedPayloads(): void
    {
        $plugin = new LaraLightPlugin();
        $frame = new MessageFrame(1, 50, 1, 24, 0, 'D000000010000000102000F');
        self::assertSame(Severity::Error, $plugin->describeMessage($frame)->severity);
        self::assertSame(15, UltiLightTelemetry::decode(24, $frame->value)['ackAge']);
        self::assertSame(4294967295, UltiLightTelemetry::decode(24, 'DFFFFFFFF0000000102FFFF')['errors']);
        self::assertNull(UltiLightTelemetry::decode(24, 'DFFFFFFFF0000000102FFFF')['ackAge']);
        self::assertSame('75 / — / — / —', UltiLightTelemetry::decode(26, 'L4BFFFFFF4BFFFFFF')['targets']);
        self::assertNull(UltiLightTelemetry::decode(26, 'L65FFFFFF4BFFFFFF'));
        self::assertNull(UltiLightTelemetry::decode(25, 'U0000'));
        self::assertNull(UltiLightTelemetry::decode(24, 'D000000010000000102000Z'));
        self::assertNull($plugin->describeMessage(new MessageFrame(1, 49, 1, 24, 0, $frame->value)));
    }

    public function testHeartbeatKeepsDiagnosticAliveWithoutRepeatingCounter(): void
    {
        $this->freezeSecond();
        config(['mqtt.incoming' => 'example/out', 'broadcasting.dashboard_enabled' => false]);
        $sensor = $this->sensor(LaraLightPlugin::DIAGNOSTIC, 50);
        $device = new UltiLightDiagnostic($sensor);
        $push = fn ($type, $value) => app(MySensorsReceiver::class)
            ->receive("example/out/42/50/1/0/$type", $value, false);
        $push(47, 'OK e=49');
        $this->travel(45)->seconds();
        $push(27, 'H00');
        $this->travel(659)->seconds();
        self::assertTrue($device->state()->available);
        self::assertSame(660, $device->state()->state['timeout']);
        self::assertSame(49, $device->state()->state['errors']);
        $this->travel(1)->seconds();
        self::assertFalse($device->state()->available);
        $push(27, 'H02');
        self::assertSame(2, $device->state()->state['code']);
        self::assertFalse($device->state()->available);
        $push(27, 'H00');
        self::assertTrue($device->state()->available);
        self::assertNull(UltiLightTelemetry::decode(27, '1'));
        self::assertStringContainsString('Signal de présence', (new LaraLightPlugin())
            ->describeMessage(new MessageFrame(1, 50, 1, 27, 0, 'H00'))->title);
    }

    public function testSharedIncidentRecoveryAndDowngrade(): void
    {
        $this->freezeSecond();
        config(['mqtt.incoming' => 'example/out', 'broadcasting.dashboard_enabled' => false]);
        $sensor = $this->sensor(LaraLightPlugin::DIAGNOSTIC, 50);
        $widget = $this->widget($sensor);
        $device = new UltiLightDiagnostic($sensor);
        $push = fn ($child, $type, $value) => app(MySensorsReceiver::class)
            ->receive("example/out/42/$child/1/0/$type", $value, false);
        foreach ([50, 51] as $child) {
            $push($child, 47, 'ERR c=2 e=1');
            $push($child, 24, 'D000000010000000102000F');
        }
        $push(50, 25, 'U00000E100000000204');
        $push(50, 26, 'L4BFFFFFFFFFFFFFF');
        $card = app(WidgetData::class)->collect(collect([$widget]))->first();
        self::assertTrue($card['state']['sharedFault']);
        self::assertSame(3600, $card['state']['uptime']);
        self::assertSame('Sous-tension', $card['state']['reset']);
        self::assertSame(2, $card['state']['recoveries']);
        self::assertSame('— / — / — / —', $card['state']['applied']);
        self::assertFalse($device->state()->available);
        $this->travel(60)->seconds();
        $push(50, 47, 'ERR c=2 e=2');
        $push(50, 24, 'D0000000200000001000000');
        $state = $device->state();
        self::assertTrue($state->available);
        self::assertFalse($state->state['sharedFault']);
        self::assertArrayNotHasKey('uptime', $state->state);
        self::assertSame(1, $state->state['incidents']);
        $this->travel(60)->seconds();
        $push(50, 47, 'OK e=49');
        self::assertArrayNotHasKey('incidents', $device->state()->state);
        self::assertSame(49, $device->state()->state['errors']);
        self::assertSame(1, $device->ackMinutes());
        $this->travel(6)->seconds();
        $push(50, 24, 'D0000000200000001000000');
        self::assertArrayNotHasKey('incidents', $device->state()->state);
    }
}
