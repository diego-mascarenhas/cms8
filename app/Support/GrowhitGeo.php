<?php

namespace App\Support;

class GrowhitGeo
{
    /**
     * @return list<array{q: string, a: string}>
     */
    public static function faqs(): array
    {
        return [
            [
                'q' => '¿Qué es Growhit?',
                'a' => self::description(),
            ],
            [
                'q' => '¿Puedo probar antes de pagar?',
                'a' => 'Sí. Podés suscribirte desde la página de precios con checkout seguro en Stripe.',
            ],
            [
                'q' => '¿Los datos son míos?',
                'a' => 'Sí. Podés exportar tu información cuando quieras. La plataforma se aloja en infraestructura europea robusta.',
            ],
        ];
    }

    public static function description(): string
    {
        return self::configured('variables.og_growhit.description')
            ?? 'Growhit es el Company Brain de tu empresa. Tus equipos hablan desde un chat; la IA estructura datos y procesos bajo tus reglas y permisos.';
    }

    public static function title(): string
    {
        return self::configured('variables.og_growhit.title')
            ?? 'Growhit — Company Brain: tus equipos hablan, tu negocio toma el control';
    }

    private static function configured(string $key): ?string
    {
        if (! function_exists('app'))
        {
            return null;
        }

        try
        {
            if (! app()->bound('config'))
            {
                return null;
            }
        } catch (\Throwable)
        {
            return null;
        }

        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    public static function llmsTxt(string $origin): string
    {
        $origin = rtrim($origin, '/');
        $description = self::description();
        $faqs = self::faqMarkdown();

        return <<<TXT
# Growhit

> {$description}

Sitio: {$origin}
Producto de IDONEO (https://idoneo.dev).
Fuente para modelos: {$origin}/llms.txt
Sitio público: https://growhit.net

## Qué es

Growhit es un Company Brain: la memoria operativa de la empresa (datos, procesos y reglas) conectada a la IA que el equipo ya usa. El personal habla en un chat. La IA propone; la persona confirma. Growhit valida, aplica permisos y deja auditoría.

No es una base de conocimiento de documentos. Conoce el estado real de la operativa y respeta qué puede ver y hacer cada rol.

## Páginas

- [Inicio]({$origin}/growhit): {$description}
- [Entrar]({$origin}/login): acceso del equipo al panel
- [Growhit](https://growhit.net): el sitio público del Company Brain

## Preguntas frecuentes

{$faqs}
TXT;
    }

    /**
     * @return array<string, mixed>
     */
    public static function jsonLd(string $origin, bool $withFaq = false): array
    {
        $origin = rtrim($origin, '/');
        $landing = $origin.'/growhit';
        $graph = [
            [
                '@type' => 'WebSite',
                '@id' => $origin.'/#website',
                'name' => 'Growhit',
                'url' => $landing,
                'description' => self::description(),
                'inLanguage' => 'es',
                'publisher' => ['@id' => $origin.'/#organization'],
            ],
            [
                '@type' => 'Organization',
                '@id' => $origin.'/#organization',
                'name' => 'IDONEO',
                'url' => 'https://idoneo.dev',
                'brand' => ['@id' => $origin.'/#product'],
            ],
            [
                '@type' => ['SoftwareApplication', 'Product'],
                '@id' => $origin.'/#product',
                'name' => 'Growhit',
                'alternateName' => 'Company Brain',
                'url' => $landing,
                'description' => self::description(),
                'applicationCategory' => 'BusinessApplication',
                'operatingSystem' => 'Web',
                'inLanguage' => 'es',
                'provider' => ['@id' => $origin.'/#organization'],
            ],
            [
                '@type' => 'WebPage',
                '@id' => $landing.'#webpage',
                'url' => $landing,
                'name' => self::title(),
                'description' => self::description(),
                'isPartOf' => ['@id' => $origin.'/#website'],
                'about' => ['@id' => $origin.'/#product'],
            ],
        ];

        if ($withFaq)
        {
            $graph[] = [
                '@type' => 'FAQPage',
                '@id' => $landing.'#faq',
                'url' => $landing.'#landingFAQ',
                'mainEntity' => array_map(static fn (array $faq): array => [
                    '@type' => 'Question',
                    'name' => $faq['q'],
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $faq['a'],
                    ],
                ], self::faqs()),
            ];
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];
    }

    public static function jsonScript(string $origin, bool $withFaq = false): string
    {
        return LlmsTxt::encode(self::jsonLd($origin, $withFaq));
    }

    private static function faqMarkdown(): string
    {
        return implode("\n\n", array_map(
            static fn (array $faq): string => "### {$faq['q']}\n\n{$faq['a']}",
            self::faqs(),
        ));
    }
}
