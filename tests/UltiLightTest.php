<?php

namespace PluginTests;

use App\Dashboards\WidgetData;
use App\Message;
use App\Mqtt\MySensorsReceiver;
use App\User;
use LaraHome\Contracts\Messages\MessageFrame;
use LaraHome\Contracts\Messages\MessageMatch;
use LaraHome\Contracts\Messages\Severity;
use Tchoblond59\LaraLight\LaraLightPlugin;
use Tchoblond59\LaraLight\UltiLightDiagnostic;
use Tchoblond59\LaraLight\UltiLightReport;

final class UltiLightTest extends TestCase
{
    public function testReportSignatureAndSeverity(): void
    {
        $plugin = new LaraLightPlugin();
        $ok = $plugin->describeMessage(new MessageFrame(1, 50, 1, 47, 0, 'OK e=49'));
        self::assertSame(MessageMatch::Signature, $ok->match);
        self::assertSame(Severity::Info, $ok->severity);
        self::assertStringContainsString('0x3E', $ok->title);
        self::assertStringContainsString('49 erreurs', $ok->title);
        $error = $plugin->describeMessage(new MessageFrame(2, 51, 1, 47, 0, 'ERR c=2 e=49', LaraLightPlugin::DIAGNOSTIC));
        self::assertSame(MessageMatch::AssociatedSensor, $error->match);
        self::assertSame(Severity::Error, $error->severity);
        self::assertStringContainsString('0x3F', $error->title);
        self::assertStringContainsString('sans réponse', $error->title);
        self::assertSame(0, UltiLightReport::parse('OK e=0')->errors);
        self::assertSame(65535, UltiLightReport::parse('ERR c=5 e=65535')->errors);
        foreach (['OK e=65536', 'ERR c=256 e=2', 'OK', "OK e=1\n", 'ERR c=2 e=-1'] as $value) {
            self::assertNull(UltiLightReport::parse($value));
        }
        foreach ([[49, 1, 47], [50, 2, 47], [50, 1, 3]] as [$child, $command, $type]) {
            self::assertNull($plugin->describeMessage(new MessageFrame(1, $child, $command, $type, 0, 'OK e=49')));
        }
    }

    public function testSilentModuleAndRecoveryKeepLastErrorWithoutSendingCommands(): void
    {
        $this->freezeSecond();
        config(['mqtt.incoming' => 'example/out', 'broadcasting.dashboard_enabled' => false]);
        $sensor = $this->sensor(LaraLightPlugin::DIAGNOSTIC, 50);
        $widget = $this->widget($sensor);
        $device = new UltiLightDiagnostic($sensor);
        self::assertNull($device->state()->state['seen']);
        $receiver = app(MySensorsReceiver::class);
        $topic = 'example/out/42/50/1/0/47';
        $receiver->receive($topic, 'ERR c=2 e=49', false);
        $at = now()->toISOString();
        self::assertSame(2, $device->state()->state['code']);
        $this->travel(60)->seconds();
        $receiver->receive($topic, 'OK e=49', false);
        $receiver->receive('example/out/42/51/1/0/47', 'ERR c=5 e=6', false);
        $card = app(WidgetData::class)->collect(collect([$widget]))->first();
        self::assertSame('ultilight', $card['component']);
        self::assertSame([], $card['actions']);
        self::assertSame(49, $card['state']['errors']);
        self::assertNull($card['state']['code']);
        self::assertSame($at, $card['state']['lastError']);
        $this->travel(179)->seconds();
        self::assertTrue($device->state()->available);
        $this->travel(1)->seconds();
        self::assertFalse($device->state()->available);
        $page = $this->get($card['settings'])->assertOk()->viewData('page');
        self::assertSame('tchoblond59/laralight::Diagnostic', $page['component']);
        self::assertSame(['ERR c=2 e=49'], array_column($page['props']['history']['data'], 'value'));
        $this->actingAs(User::factory()->create())->get($card['settings'])->assertForbidden();
        self::assertSame(3, Message::count());
    }
}
