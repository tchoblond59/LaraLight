<?php

namespace PluginTests;

use LaraHome\Contracts\Messages\MessageFrame;
use LaraHome\Contracts\Messages\MessageMatch;
use PHPUnit\Framework\TestCase;
use Tchoblond59\LaraLight\LaraLightPlugin;

final class DimmerDescriptionTest extends TestCase
{
    public function testSettingsAndEchoesUseThePhysicalChannel(): void
    {
        $plugin = new LaraLightPlugin();
        foreach ([
            [30, 24, '255', 'Variateur 1 · Canal 1 · Durée du fondu · 255 s'],
            [31, 25, '15', 'Variateur 1 · Canal 1 · Intensité minimale · 15 %'],
            [74, 26, '90', 'Variateur 2 · Canal 4 · Intensité maximale · 90 %'],
            [75, 27, '0', 'Variateur 2 · Canal 4 · Fondu progressif désactivé'],
            [45, 27, '1', 'Variateur 1 · Canal 4 · Fondu progressif activé'],
        ] as [$child, $type, $value, $expected]) {
            $report = $plugin->describeMessage(new MessageFrame(1, $child, 1, $type, 0, $value));
            self::assertSame($expected, $report->title);
            self::assertSame(MessageMatch::Signature, $report->match);
            $echo = $plugin->describeMessage(new MessageFrame(1, $child, 1, $type, 1, $value));
            self::assertStringContainsString('ACK reçu', $echo->title);
        }
    }

    public function testLegacyLightNeedsAnAssociatedSensor(): void
    {
        $plugin = new LaraLightPlugin();
        self::assertNull($plugin->describeMessage(new MessageFrame(1, 10, 1, 25, 0, '15')));
        $direct = $plugin->describeMessage(new MessageFrame(1, 10, 1, 25, 0, '15', LaraLightPlugin::TYPE));
        self::assertSame('Variateur 1 · Canal 1 · Intensité minimale · 15 %', $direct->title);
    }

    public function testReadRequestAndSnapshot(): void
    {
        $plugin = new LaraLightPlugin();
        $ack = $plugin->describeMessage(new MessageFrame(1, 23, 2, 47, 1, 'R012345ABCDEF', LaraLightPlugin::TYPE));
        self::assertStringContainsString('ACK reçu · Demande de lecture', $ack->title);
        $reply = $plugin->describeMessage(new MessageFrame(1, 23, 1, 47, 0, 'S012345ABCDEFFF0C5F00', LaraLightPlugin::TYPE));
        self::assertSame(MessageMatch::AssociatedSensor, $reply->match);
        self::assertSame('Variateur 2 · Canal 4 · Configuration reçue · Min 12 % · Max 95 % · Transition 255 s · Fondu désactivé', $reply->title);
    }

    public function testMalformedAndUnrelatedFramesAreIgnored(): void
    {
        $plugin = new LaraLightPlugin();
        foreach ([[31, 24, '15'], [30, 24, '256'], [31, 25, '101'], [32, 26, '-1'], [33, 27, '2'],
            [1, 25, '13'], [23, 47, 'S012345ABCD'], [23, 47, 'S012345ABCDEF03640B01']] as [$child, $type, $value]) {
            self::assertNull($plugin->describeMessage(new MessageFrame(1, $child, 1, $type, 0, $value)));
        }
        self::assertNull($plugin->describeMessage(new MessageFrame(1, 31, 1, 25, 0, '5', 'another:device')));
    }
}
