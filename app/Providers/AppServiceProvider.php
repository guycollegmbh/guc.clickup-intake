<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateOutlookAddin;
use App\Intake\RuleMatcher;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Azure\AzureExtendSocialite;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Rules are loaded once per request or job (triage table).
        $this->app->scoped(RuleMatcher::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Event::listen(SocialiteWasCalled::class, [AzureExtendSocialite::class, 'handle']);

        FilamentTimezone::set(config('intake.display_timezone'));

        $this->configureOutlookAddinLimits();
    }

    /**
     * Outlook sidebar (E12): per user after sign-in, and a generous limit per address before it
     * (the whole office may share one address).
     */
    private function configureOutlookAddinLimits(): void
    {
        $tooMany = fn () => response()->json(['message' => 'Zu viele Anfragen. Bitte kurz warten.'], 429);

        RateLimiter::for('outlook-addin', fn (Request $request): Limit => Limit::perMinute(AuthenticateOutlookAddin::REQUESTS_PER_MINUTE)
            ->by('user:'.$request->user()?->getAuthIdentifier())
            ->response($tooMany));

        RateLimiter::for('outlook-addin-ip', fn (Request $request): Limit => Limit::perMinute(AuthenticateOutlookAddin::REQUESTS_PER_MINUTE_PER_ADDRESS)
            ->by('ip:'.$request->ip())
            ->response($tooMany));
    }
}
