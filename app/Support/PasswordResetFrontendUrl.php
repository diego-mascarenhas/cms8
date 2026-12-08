<?php

namespace App\Support;

use App\Mail\PasswordResetMail;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;

class PasswordResetFrontendUrl
{
    public static function register(): void
    {
        ResetPassword::createUrlUsing(function (object $notifiable, string $token): string
        {
            return self::urlFor($notifiable, $token, request());
        });

        ResetPassword::toMailUsing(function (object $notifiable, string $token)
        {
            $url = self::urlFor($notifiable, $token, request());
            $brand = FrontendAppBrand::resolve(request(), $url);
            $expire = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

            return new PasswordResetMail($url, $brand, $expire);
        });
    }

    public static function urlFor(object $notifiable, string $token, Request $request): string
    {
        $email = $notifiable instanceof User
            ? $notifiable->getEmailForPasswordReset()
            : (string) ($notifiable->email ?? '');

        $frontend = self::resolve($request);
        if ($frontend !== null)
        {
            return $frontend.'/reset-password?'.http_build_query([
                'token' => $token,
                'email' => $email,
            ]);
        }

        return url(route('password.reset', [
            'token' => $token,
            'email' => $email,
        ]));
    }

    public static function urlForUser(User $user, string $token): string
    {
        $email = $user->getEmailForPasswordReset();
        $frontend = rtrim((string) config('services.assistant.url'), '/');
        if ($frontend === '')
        {
            $frontend = self::allowed()[0] ?? '';
        }

        if ($frontend !== '')
        {
            return $frontend.'/reset-password?'.http_build_query([
                'token' => $token,
                'email' => $email,
            ]);
        }

        return url(route('password.reset', [
            'token' => $token,
            'email' => $email,
        ]));
    }

    public static function resolve(Request $request): ?string
    {
        $requested = rtrim((string) $request->input('frontend_url', ''), '/');
        $allowed = self::allowed();

        if ($requested !== '' && in_array($requested, $allowed, true))
        {
            return $requested;
        }

        $brand = strtolower(trim((string) $request->input('brand', '')));
        if ($brand !== '')
        {
            $fromBrand = self::originForBrand($brand);
            if ($fromBrand !== null)
            {
                return $fromBrand;
            }
        }

        if ($request->is('api/auth/forgot-password'))
        {
            return $allowed[0] ?? null;
        }

        return null;
    }

    public static function originForBrand(string $brand): ?string
    {
        $urls = config('frontend_apps.brands.'.$brand.'.urls', []);
        if (! is_array($urls))
        {
            return null;
        }

        foreach ($urls as $url)
        {
            $normalized = rtrim((string) $url, '/');
            if ($normalized !== '')
            {
                return $normalized;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function allowed(): array
    {
        $allowed = FrontendAppBrand::allowedOrigins();

        foreach ([
            config('services.assistant.url'),
            config('services.mailer.url'),
            config('services.affiliates.url'),
            config('services.ads.url'),
            config('services.projects.url'),
            config('services.communications.url'),
            config('services.shop.url'),
            config('services.paid_ads.spa_url'),
            config('services.revisionalpha.url'),
        ] as $candidate)
        {
            $normalized = rtrim((string) $candidate, '/');
            if ($normalized !== '')
            {
                $allowed[] = $normalized;
            }
        }

        return array_values(array_unique($allowed));
    }
}
