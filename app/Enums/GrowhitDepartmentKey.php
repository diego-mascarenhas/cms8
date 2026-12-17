<?php

namespace App\Enums;

enum GrowhitDepartmentKey: string
{
    case Direction = 'direction';
    case Commercial = 'commercial';
    case Marketing = 'marketing';
    case Operations = 'operations';
    case Administration = 'administration';
    case HumanResources = 'human_resources';
    case Technology = 'technology';
    case Development = 'development';
    case CustomerService = 'customer_service';

    public function label(): string
    {
        return match ($this)
        {
            self::Direction => 'Dirección',
            self::Commercial => 'Comercial',
            self::Marketing => 'Marketing',
            self::Operations => 'Producción',
            self::Administration => 'Administración',
            self::HumanResources => 'Recursos Humanos',
            self::Technology => 'Tecnología',
            self::Development => 'Desarrollo',
            self::CustomerService => 'Atención al cliente',
        };
    }

    public function color(): string
    {
        return match ($this)
        {
            self::Direction => '#b499ff',
            self::Commercial => '#b4ff88',
            self::Marketing => '#ff8bb2',
            self::Operations => '#66cdff',
            self::Administration => '#feff9c',
            self::HumanResources => '#5ee7ba',
            self::Technology => '#88e1ff',
            self::Development => '#66a3ff',
            self::CustomerService => '#ffbd66',
        };
    }

    public function icon(): string
    {
        return match ($this)
        {
            self::Direction => 'building',
            self::Commercial => 'briefcase',
            self::Marketing => 'megaphone',
            self::Operations => 'package',
            self::Administration => 'clipboard',
            self::HumanResources => 'users',
            self::Technology => 'code',
            self::Development => 'code',
            self::CustomerService => 'headset',
        };
    }

    /**
     * Legacy shared names that map onto this standard key.
     *
     * @return list<string>
     */
    public function aliases(): array
    {
        return match ($this)
        {
            self::Marketing => ['Publicidad'],
            self::Operations => ['Operaciones'],
            self::Technology => ['Técnica'],
            default => [],
        };
    }

    /**
     * Shared catalog rows for Growhit Game. Display names may be overridden per team;
     * these keys stay stable so section tasks can be assigned reliably.
     *
     * @return list<array{key: self, name: string, color: string, icon: string}>
     */
    public static function standards(): array
    {
        return array_map(
            fn (self $key): array => [
                'key' => $key,
                'name' => $key->label(),
                'color' => $key->color(),
                'icon' => $key->icon(),
            ],
            self::cases(),
        );
    }

    /**
     * Default shared catalog for new installs / seeder.
     *
     * @return list<array{key: self, name: string, color: string, icon: string}>
     */
    public static function defaults(): array
    {
        return array_map(
            fn (self $key): array => [
                'key' => $key,
                'name' => $key->label(),
                'color' => $key->color(),
                'icon' => $key->icon(),
            ],
            [
                self::Direction,
                self::Administration,
                self::Commercial,
                self::Operations,
                self::Marketing,
            ],
        );
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function tryFromName(string $name): ?self
    {
        $normalized = mb_strtolower(trim($name));

        foreach (self::cases() as $key)
        {
            if (mb_strtolower($key->label()) === $normalized)
            {
                return $key;
            }

            foreach ($key->aliases() as $alias)
            {
                if (mb_strtolower($alias) === $normalized)
                {
                    return $key;
                }
            }
        }

        return null;
    }
}
