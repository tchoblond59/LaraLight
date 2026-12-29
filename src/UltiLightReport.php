<?php

declare(strict_types=1);

namespace Tchoblond59\LaraLight;

final readonly class UltiLightReport
{
    private function __construct(public int $errors, public ?int $code) {}

    public static function address(int $child): ?string
    {
        return match ($child) {
            50 => '0x3E',
            51 => '0x3F',
            default => null,
        };
    }

    public static function parse(string $value): ?self
    {
        if (!preg_match('/\A(?:OK|ERR c=([0-9]{1,3})) e=([0-9]{1,5})\z/', $value, $fields)
            || (int) $fields[2] > 65535 || (int) $fields[1] > 255) {
            return null;
        }

        return new self((int) $fields[2], $fields[1] === '' ? null : (int) $fields[1]);
    }

    public function detail(): string
    {
        return self::errorLabel($this->code);
    }

    public static function errorLabel(?int $code): string
    {
        return match ($code) {
            null => 'Aucune erreur I²C récente',
            1 => 'Données I²C trop longues',
            2 => 'Adresse I²C sans réponse',
            3 => 'Données I²C non acquittées',
            4 => 'Erreur de communication I²C',
            5 => 'Délai I²C dépassé',
            default => "Erreur I²C de code {$code}",
        };
    }
}
