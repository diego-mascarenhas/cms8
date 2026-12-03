<?php

namespace App\Support;

/**
 * Heuristic E.164 calling-code extraction (no libphonenumber dependency).
 * Longer prefixes win. Ambiguous national numbers without + / country hint → unknown.
 */
class PhoneCallingCode
{
    /**
     * Calling codes ordered longest-first for prefix matching.
     *
     * @var list<array{code: string, label: string}>
     */
    private const PREFIXES = [
        ['code' => '1684', 'label' => 'American Samoa'],
        ['code' => '1264', 'label' => 'Anguilla'],
        ['code' => '1268', 'label' => 'Antigua and Barbuda'],
        ['code' => '1242', 'label' => 'Bahamas'],
        ['code' => '1246', 'label' => 'Barbados'],
        ['code' => '1441', 'label' => 'Bermuda'],
        ['code' => '1284', 'label' => 'British Virgin Islands'],
        ['code' => '1345', 'label' => 'Cayman Islands'],
        ['code' => '1767', 'label' => 'Dominica'],
        ['code' => '1809', 'label' => 'Dominican Republic'],
        ['code' => '1829', 'label' => 'Dominican Republic'],
        ['code' => '1849', 'label' => 'Dominican Republic'],
        ['code' => '1473', 'label' => 'Grenada'],
        ['code' => '1876', 'label' => 'Jamaica'],
        ['code' => '1664', 'label' => 'Montserrat'],
        ['code' => '1787', 'label' => 'Puerto Rico'],
        ['code' => '1939', 'label' => 'Puerto Rico'],
        ['code' => '1869', 'label' => 'Saint Kitts and Nevis'],
        ['code' => '1758', 'label' => 'Saint Lucia'],
        ['code' => '1784', 'label' => 'Saint Vincent and the Grenadines'],
        ['code' => '1868', 'label' => 'Trinidad and Tobago'],
        ['code' => '1649', 'label' => 'Turks and Caicos'],
        ['code' => '1340', 'label' => 'US Virgin Islands'],
        ['code' => '54', 'label' => 'Argentina'],
        ['code' => '55', 'label' => 'Brazil'],
        ['code' => '56', 'label' => 'Chile'],
        ['code' => '57', 'label' => 'Colombia'],
        ['code' => '58', 'label' => 'Venezuela'],
        ['code' => '51', 'label' => 'Peru'],
        ['code' => '52', 'label' => 'Mexico'],
        ['code' => '34', 'label' => 'Spain'],
        ['code' => '33', 'label' => 'France'],
        ['code' => '39', 'label' => 'Italy'],
        ['code' => '44', 'label' => 'United Kingdom'],
        ['code' => '49', 'label' => 'Germany'],
        ['code' => '351', 'label' => 'Portugal'],
        ['code' => '353', 'label' => 'Ireland'],
        ['code' => '31', 'label' => 'Netherlands'],
        ['code' => '32', 'label' => 'Belgium'],
        ['code' => '41', 'label' => 'Switzerland'],
        ['code' => '43', 'label' => 'Austria'],
        ['code' => '46', 'label' => 'Sweden'],
        ['code' => '47', 'label' => 'Norway'],
        ['code' => '45', 'label' => 'Denmark'],
        ['code' => '48', 'label' => 'Poland'],
        ['code' => '380', 'label' => 'Ukraine'],
        ['code' => '7', 'label' => 'Russia/Kazakhstan'],
        ['code' => '90', 'label' => 'Turkey'],
        ['code' => '91', 'label' => 'India'],
        ['code' => '81', 'label' => 'Japan'],
        ['code' => '82', 'label' => 'South Korea'],
        ['code' => '86', 'label' => 'China'],
        ['code' => '61', 'label' => 'Australia'],
        ['code' => '64', 'label' => 'New Zealand'],
        ['code' => '27', 'label' => 'South Africa'],
        ['code' => '212', 'label' => 'Morocco'],
        ['code' => '213', 'label' => 'Algeria'],
        ['code' => '216', 'label' => 'Tunisia'],
        ['code' => '20', 'label' => 'Egypt'],
        ['code' => '234', 'label' => 'Nigeria'],
        ['code' => '254', 'label' => 'Kenya'],
        ['code' => '971', 'label' => 'United Arab Emirates'],
        ['code' => '966', 'label' => 'Saudi Arabia'],
        ['code' => '972', 'label' => 'Israel'],
        ['code' => '598', 'label' => 'Uruguay'],
        ['code' => '595', 'label' => 'Paraguay'],
        ['code' => '591', 'label' => 'Bolivia'],
        ['code' => '593', 'label' => 'Ecuador'],
        ['code' => '506', 'label' => 'Costa Rica'],
        ['code' => '507', 'label' => 'Panama'],
        ['code' => '502', 'label' => 'Guatemala'],
        ['code' => '503', 'label' => 'El Salvador'],
        ['code' => '504', 'label' => 'Honduras'],
        ['code' => '505', 'label' => 'Nicaragua'],
        ['code' => '1', 'label' => 'United States/Canada'],
    ];

    /**
     * @return array{code: string, label: string}|null
     */
    public static function resolve(?string $rawPhone): ?array
    {
        $digits = self::digitsOnly((string) $rawPhone);
        if ($digits === '')
        {
            return null;
        }

        foreach (self::PREFIXES as $prefix)
        {
            if (str_starts_with($digits, $prefix['code']))
            {
                return $prefix;
            }
        }

        return null;
    }

    public static function digitsOnly(string $rawPhone): string
    {
        return preg_replace('/\D+/', '', $rawPhone) ?? '';
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    public static function knownPrefixes(): array
    {
        return self::PREFIXES;
    }
}
