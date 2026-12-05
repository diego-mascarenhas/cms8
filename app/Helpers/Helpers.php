<?php

namespace App\Helpers;

use Config;

class Helpers
{
    public static function appClasses()
    {
        $data = config('custom.custom');

        // default data array
        $DefaultData = [
            'myLayout' => 'vertical',
            'myTheme' => 'theme-default',
            'myStyle' => 'light',
            'myRTLSupport' => true,
            'myRTLMode' => true,
            'hasCustomizer' => true,
            'showDropdownOnHover' => true,
            'displayCustomizer' => true,
            'contentLayout' => 'compact',
            'headerType' => 'fixed',
            'navbarType' => 'fixed',
            'menuFixed' => true,
            'menuCollapsed' => false,
            'footerFixed' => false,
            'showSearch' => true,
            'showLanguageSelector' => true,
            'showQuickAccess' => false,
            'showNotifications' => true,
            'defaultLanguage' => 'es',
            'customizerControls' => [
                'rtl',
                'style',
                'headerType',
                'contentLayout',
                'layoutCollapsed',
                'showDropdownOnHover',
                'layoutNavbarOptions',
                'themes',
            ],
        ];

        // if any key missing of array from custom.php file it will be merge and set a default value from dataDefault array and store in data variable
        $data = array_merge($DefaultData, $data);

        // All options available in the template
        $allOptions = [
            'myLayout' => ['vertical', 'horizontal', 'blank', 'front'],
            'menuCollapsed' => [true, false],
            'hasCustomizer' => [true, false],
            'showDropdownOnHover' => [true, false],
            'displayCustomizer' => [true, false],
            'contentLayout' => ['compact', 'wide'],
            'headerType' => ['fixed', 'static'],
            'navbarType' => ['fixed', 'static', 'hidden'],
            'myStyle' => ['light', 'dark', 'system'],
            'myTheme' => ['theme-default', 'theme-bordered', 'theme-semi-dark'],
            'myRTLSupport' => [true, false],
            'myRTLMode' => [true, false],
            'menuFixed' => [true, false],
            'footerFixed' => [true, false],
            'showSearch' => [true, false],
            'showLanguageSelector' => [true, false],
            'showQuickAccess' => [true, false],
            'showNotifications' => [true, false],
            'customizerControls' => [],
            'defaultLanguage' => ['en' => 'en', 'es' => 'es', 'fr' => 'fr', 'de' => 'de', 'it' => 'it', 'pt' => 'pt'],
        ];

        // if myLayout value empty or not match with default options in custom.php config file then set a default value
        foreach ($allOptions as $key => $value)
        {
            if (array_key_exists($key, $DefaultData))
            {
                if (gettype($DefaultData[$key]) === gettype($data[$key]))
                {
                    // data key should be string
                    if (is_string($data[$key]))
                    {
                        // data key should not be empty
                        if (isset($data[$key]) && $data[$key] !== null)
                        {
                            // data key should not be exist inside allOptions array's sub array
                            if (! array_key_exists($data[$key], $value))
                            {
                                // ensure that passed value should be match with any of allOptions array value
                                $result = array_search($data[$key], $value, 'strict');
                                if (empty($result) && $result !== 0)
                                {
                                    $data[$key] = $DefaultData[$key];
                                }
                            }
                        } else
                        {
                            // if data key not set or
                            $data[$key] = $DefaultData[$key];
                        }
                    }
                } else
                {
                    $data[$key] = $DefaultData[$key];
                }
            }
        }
        $styleVal = $data['myStyle'] == 'dark' ? 'dark' : 'light';
        if (isset($_COOKIE['style']))
        {
            $styleVal = $_COOKIE['style'];
        }
        // layout classes
        $layoutClasses = [
            'layout' => $data['myLayout'],
            'theme' => $data['myTheme'],
            'style' => $styleVal,
            'styleOpt' => $data['myStyle'],
            'rtlSupport' => $data['myRTLSupport'],
            'rtlMode' => $data['myRTLMode'],
            'textDirection' => $data['myRTLMode'],
            'menuCollapsed' => $data['menuCollapsed'],
            'hasCustomizer' => $data['hasCustomizer'],
            'showDropdownOnHover' => $data['showDropdownOnHover'],
            'displayCustomizer' => $data['displayCustomizer'],
            'contentLayout' => $data['contentLayout'],
            'headerType' => $data['headerType'],
            'navbarType' => $data['navbarType'],
            'menuFixed' => $data['menuFixed'],
            'footerFixed' => $data['footerFixed'],
            'showSearch' => $data['showSearch'],
            'showLanguageSelector' => $data['showLanguageSelector'],
            'showQuickAccess' => $data['showQuickAccess'],
            'showNotifications' => $data['showNotifications'],
            'defaultLanguage' => $data['defaultLanguage'],
            'customizerControls' => $data['customizerControls'],
        ];

        // sidebar Collapsed
        if ($layoutClasses['menuCollapsed'] == true)
        {
            $layoutClasses['menuCollapsed'] = 'layout-menu-collapsed';
        }

        // Header Type
        if ($layoutClasses['headerType'] == 'fixed')
        {
            $layoutClasses['headerType'] = 'layout-menu-fixed';
        }
        // Navbar Type
        if ($layoutClasses['navbarType'] == 'fixed')
        {
            $layoutClasses['navbarType'] = 'layout-navbar-fixed';
        } elseif ($layoutClasses['navbarType'] == 'static')
        {
            $layoutClasses['navbarType'] = '';
        } else
        {
            $layoutClasses['navbarType'] = 'layout-navbar-hidden';
        }

        // Menu Fixed
        if ($layoutClasses['menuFixed'] == true)
        {
            $layoutClasses['menuFixed'] = 'layout-menu-fixed';
        }

        // Footer Fixed
        if ($layoutClasses['footerFixed'] == true)
        {
            $layoutClasses['footerFixed'] = 'layout-footer-fixed';
        }

        // RTL Supported template
        if ($layoutClasses['rtlSupport'] == true)
        {
            $layoutClasses['rtlSupport'] = '/rtl';
        }

        // RTL Layout/Mode
        if ($layoutClasses['rtlMode'] == true)
        {
            $layoutClasses['rtlMode'] = 'rtl';
            $layoutClasses['textDirection'] = 'rtl';
        } else
        {
            $layoutClasses['rtlMode'] = 'ltr';
            $layoutClasses['textDirection'] = 'ltr';
        }

        // Show DropdownOnHover for Horizontal Menu
        if ($layoutClasses['showDropdownOnHover'] == true)
        {
            $layoutClasses['showDropdownOnHover'] = true;
        } else
        {
            $layoutClasses['showDropdownOnHover'] = false;
        }

        // To hide/show display customizer UI, not js
        if ($layoutClasses['displayCustomizer'] == true)
        {
            $layoutClasses['displayCustomizer'] = true;
        } else
        {
            $layoutClasses['displayCustomizer'] = false;
        }

        return $layoutClasses;
    }

    public static function updatePageConfig($pageConfigs)
    {
        $demo = 'custom';
        if (isset($pageConfigs))
        {
            if (count($pageConfigs) > 0)
            {
                foreach ($pageConfigs as $config => $val)
                {
                    Config::set('custom.'.$demo.'.'.$config, $val);
                }
            }
        }
    }

    /**
     * Map language codes to country codes for flag display
     * This resolves issues with languages like Japanese (ja) that use different country codes (jp) for flags
     *
     * @param  string  $languageCode  ISO language code
     * @return string Country code to use for flag display
     */
    public static function getLanguageFlag($languageCode)
    {
        $languageToCountryMap = [
            'ja' => 'jp', // Japanese -> Japan
            'ko' => 'kr', // Korean -> South Korea
            'zh' => 'cn', // Chinese -> China
            'en' => 'gb', // English -> Great Britain (default)
            'ar' => 'sa', // Arabic -> Saudi Arabia
            // Add more mappings as needed
        ];

        return $languageToCountryMap[$languageCode] ?? $languageCode;
    }

    /**
     * Format a numeric amount using Spanish locale (comma decimals, dot thousands).
     */
    public static function formatDecimal(float|int|null $amount, int $decimals = 2): string
    {
        return number_format((float) $amount, $decimals, ',', '.');
    }

    /**
     * Parse user-entered decimal amounts (Spanish or English) into a normalized dot-decimal string.
     */
    public static function parseDecimalInput(mixed $value): ?string
    {
        if ($value === null || $value === '')
        {
            return null;
        }

        $normalized = preg_replace('/\s+/u', '', trim((string) $value)) ?? '';

        if ($normalized === '')
        {
            return null;
        }

        $hasComma = str_contains($normalized, ',');
        $hasDot = str_contains($normalized, '.');

        if ($hasComma && $hasDot)
        {
            if (strrpos($normalized, ',') > strrpos($normalized, '.'))
            {
                $normalized = str_replace('.', '', $normalized);
                $normalized = str_replace(',', '.', $normalized);
            } else
            {
                $normalized = str_replace(',', '', $normalized);
            }
        } elseif ($hasComma)
        {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        }

        if (! is_numeric($normalized))
        {
            return trim((string) $value);
        }

        return number_format((float) $normalized, 2, '.', '');
    }

    /**
     * Format money amount with currency
     *
     * @param  float  $amount  Amount to format
     * @param  string  $currency  Currency code (USD, ARS, EUR, etc.)
     * @param  int  $decimals  Number of decimal places
     * @return string Formatted money string
     */
    public static function formatMoney($amount, $currency = 'USD', $decimals = 2)
    {
        $symbols = [
            'USD' => '$',
            'ARS' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'BRL' => 'R$',
            'MXN' => '$',
        ];

        $symbol = $symbols[$currency] ?? $currency.' ';
        $formattedAmount = self::formatDecimal($amount, $decimals);

        return $symbol.$formattedAmount;
    }

    /**
     * Format money amount with currency using Laravel Cashier Money class
     *
     * @param  int  $amount  Amount in cents
     * @param  string  $currency  Currency code
     * @return string Formatted money string
     */
    public static function formatMoneyFromCents($amount, $currency = 'USD')
    {
        return \Laravel\Cashier\Cashier::formatAmount($amount, $currency);
    }

    /**
     * Format large numbers in a compact way (1.2K, 1.5M, etc.)
     */
    public static function formatCompactNumber($number)
    {
        if ($number < 1000)
        {
            return number_format($number);
        }

        if ($number < 1000000)
        {
            return round($number / 1000, 1).'K';
        }

        if ($number < 1000000000)
        {
            return round($number / 1000000, 1).'M';
        }

        return round($number / 1000000000, 1).'B';
    }

    /**
     * Return the URL for a logo variant, checking file existence and falling back when missing.
     *
     * Naming follows the app theme (same as Vuexy light-style / dark-style), not ink color:
     * - light / iso_light — logo for light backgrounds (typically dark ink)
     * - dark / iso_dark — logo for dark backgrounds (typically light ink)
     */
    public static function logoAsset(string $variant): string
    {
        $logo = self::activeLogoConfig();
        $variantToPath = [
            'dark' => $logo['path_dark'] ?? 'assets/logo-dark.svg',
            'light' => $logo['path_light'] ?? 'assets/logo-light.svg',
            'iso' => $logo['path_iso'] ?? 'assets/logo-iso.svg',
            'iso_dark' => $logo['path_iso_dark'] ?? 'assets/logo-iso-dark.svg',
            'iso_light' => $logo['path_iso_light'] ?? 'assets/logo-iso-light.svg',
        ];
        $fallbackForVariant = [
            'dark' => $logo['fallback'] ?? 'assets/logo.svg',
            'light' => $logo['fallback'] ?? 'assets/logo.svg',
            'iso' => $logo['iso_fallback'] ?? 'assets/logo-iso.svg',
            'iso_dark' => $logo['iso_fallback'] ?? 'assets/logo-iso.svg',
            'iso_light' => $logo['iso_fallback'] ?? 'assets/logo-iso.svg',
        ];
        if (! array_key_exists($variant, $variantToPath))
        {
            return asset($logo['fallback'] ?? 'assets/logo.svg');
        }
        $path = $variantToPath[$variant];
        $fallback = $fallbackForVariant[$variant];
        $fullPath = public_path($path);

        return file_exists($fullPath) ? asset($path) : asset($fallback);
    }

    /**
     * Logo for budget/quote sheets and emails.
     * Uses APP_LOGO_BUDGET_PATH when set (absolute URL or public file); otherwise the light-theme logo.
     */
    public static function budgetLogoAsset(): string
    {
        $override = trim((string) config('variables.logo.budget_path', ''));

        if ($override === '')
        {
            return self::logoAsset('light');
        }

        if (filter_var($override, FILTER_VALIDATE_URL))
        {
            return $override;
        }

        $path = ltrim($override, '/');
        $fullPath = public_path($path);

        return file_exists($fullPath)
            ? asset($path)
            : self::logoAsset('light');
    }

    /**
     * Logo URL for the current (or given) UI style: light|dark.
     */
    public static function logoAssetForStyle(?string $style = null): string
    {
        $style ??= self::appClasses()['style'] ?? 'light';

        return self::logoAsset($style === 'dark' ? 'dark' : 'light');
    }

    /**
     * Path for Vuexy switchImage data-app-*-img attributes (relative to assets/img/).
     */
    public static function logoThemeDataImg(string $variant): string
    {
        $logo = self::activeLogoConfig();
        $path = $variant === 'dark'
            ? ($logo['path_dark'] ?? 'assets/logo-dark.svg')
            : ($logo['path_light'] ?? 'assets/logo-light.svg');
        $path = ltrim(str_replace('\\', '/', (string) $path), '/');

        if (str_starts_with($path, 'assets/'))
        {
            $path = substr($path, strlen('assets/'));
        }

        return '../'.$path;
    }

    /**
     * Idoneo is the default mark. Growhit hosts use the Growhit wordmark.
     * mi.humano.app uses the Humano hand.
     *
     * @return array<string, mixed>
     */
    private static function activeLogoConfig(): array
    {
        $logo = config('variables.logo');

        if (! is_array($logo))
        {
            $logo = [];
        }

        if (self::requestUsesHumanoLogo())
        {
            $humano = config('variables.logo_humano');

            return is_array($humano) ? array_merge($logo, $humano) : $logo;
        }

        if (self::requestUsesGrowhitLogo())
        {
            $growhit = config('variables.logo_growhit');

            return is_array($growhit) ? array_merge($logo, $growhit) : $logo;
        }

        return $logo;
    }

    private static function requestUsesHumanoLogo(): bool
    {
        if (! app()->bound('request'))
        {
            return false;
        }

        $host = strtolower(request()->getHost());
        $hosts = config('variables.logo_humano_hosts', []);

        if (! is_array($hosts))
        {
            return false;
        }

        return in_array($host, $hosts, true);
    }

    /**
     * Growhit hosts share the Growhit mark and palette. Idoneo and Humano hosts do not.
     */
    public static function usesGrowhitBrand(): bool
    {
        return self::requestUsesGrowhitLogo();
    }

    private static function requestUsesGrowhitLogo(): bool
    {
        if (! app()->bound('request'))
        {
            return false;
        }

        $host = strtolower(request()->getHost());
        if ($host === 'growhit.net' || str_ends_with($host, '.growhit.net'))
        {
            return true;
        }

        $hosts = config('variables.logo_growhit_hosts', []);

        return is_array($hosts) && in_array($host, $hosts, true);
    }

    /**
     * Share card for the current host. Growhit hosts use the same card as growhit.net.
     *
     * @return array{
     *     brand: string,
     *     title: string,
     *     description: string,
     *     site_name: string,
     *     locale: string,
     *     image: string,
     *     image_width: int,
     *     image_height: int,
     *     image_alt: string
     * }
     */
    public static function openGraph(): array
    {
        if (self::requestUsesGrowhitLogo())
        {
            $growhit = config('variables.og_growhit');

            if (! is_array($growhit))
            {
                $growhit = [];
            }

            $path = (string) ($growhit['image'] ?? 'og.png');

            return [
                'brand' => 'growhit',
                'title' => (string) ($growhit['title'] ?? 'Growhit'),
                'description' => (string) ($growhit['description'] ?? ''),
                'site_name' => (string) ($growhit['site_name'] ?? 'Growhit'),
                'locale' => (string) ($growhit['locale'] ?? 'es_AR'),
                'image' => str_starts_with($path, 'http') ? $path : url('/'.ltrim($path, '/')),
                'image_width' => (int) ($growhit['image_width'] ?? 1200),
                'image_height' => (int) ($growhit['image_height'] ?? 630),
                'image_alt' => (string) ($growhit['image_alt'] ?? 'Growhit'),
            ];
        }

        $path = (string) config('variables.ogImage', 'assets/logo.png');

        return [
            'brand' => 'default',
            'title' => '',
            'description' => '',
            'site_name' => (string) config('variables.templateName'),
            'locale' => str_replace('-', '_', app()->getLocale()),
            'image' => str_starts_with($path, 'http') ? $path : url('/'.ltrim($path, '/')),
            'image_width' => (int) config('variables.ogImageWidth', 1200),
            'image_height' => (int) config('variables.ogImageHeight', 630),
            'image_alt' => (string) config('variables.ogImageAlt', config('variables.templateName')),
        ];
    }

    /**
     * Round hours up to the next 30-minute step (e.g. 0.9 → 1.0, 1.2 → 1.5).
     */
    public static function ceilHoursToHalfHour(mixed $hours): ?float
    {
        if ($hours === null || $hours === '' || ! is_numeric($hours) || (float) $hours < 0)
        {
            return null;
        }

        $rawMinutes = ((float) $hours) * 60;
        if ($rawMinutes <= 0)
        {
            return 0.0;
        }

        $ceiledMinutes = (int) (ceil($rawMinutes / 30) * 30);

        return $ceiledMinutes / 60;
    }

    /**
     * Format decimal hours as a human-readable duration (e.g. 1.5 → "1 h 30 min").
     * Zero is "0 min"; missing/invalid values are "—".
     * When $ceilToHalfHour is true, minutes are rounded up in 30-minute steps.
     */
    public static function formatHoursHuman(mixed $hours, bool $ceilToHalfHour = false): string
    {
        if ($ceilToHalfHour)
        {
            $hours = self::ceilHoursToHalfHour($hours);
        }

        if ($hours === null || $hours === '' || ! is_numeric($hours) || (float) $hours < 0)
        {
            return '—';
        }

        $totalMinutes = (int) round(((float) $hours) * 60);
        $wholeHours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        if ($wholeHours > 0 && $minutes === 30)
        {
            return $wholeHours === 1 ? '1 hora y media' : $wholeHours.' horas y media';
        }

        if ($wholeHours > 0 && $minutes > 0)
        {
            return $wholeHours.' h '.$minutes.' min';
        }

        if ($wholeHours > 0)
        {
            return $wholeHours.' h';
        }

        return $minutes.' min';
    }
}
