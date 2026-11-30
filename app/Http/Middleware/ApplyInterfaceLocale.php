<?php

namespace App\Http\Middleware;

use App\Enums\OrganizationType;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Publisher, advertiser and partner users may use the console in Arabic.
 * Staff workspaces always stay in English, so operational wording is stable.
 */
final class ApplyInterfaceLocale
{
    public const SUPPORTED = ['en', 'ar'];

    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(self::for($request->user()));

        return $next($request);
    }

    public static function for(?\App\Models\User $user): string
    {
        if (! $user || ! self::clientWorkspace($user) || ! in_array($user->locale, self::SUPPORTED, true)) {
            return 'en';
        }

        return $user->locale;
    }

    public static function clientWorkspace(\App\Models\User $user): bool
    {
        return in_array($user->organization?->type, [OrganizationType::Publisher, OrganizationType::Advertiser, OrganizationType::Partner], true);
    }
}
