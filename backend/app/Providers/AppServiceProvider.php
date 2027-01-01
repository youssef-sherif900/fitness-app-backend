<?php

namespace App\Providers;

use App\Services\Auth\JwksSocialVerifier;
use App\Services\Auth\SocialTokenVerifier;
use App\Services\Coach\AdherenceCalculator;
use App\Services\Coach\CallSlotCalculator;
use App\Services\Coach\CoachContextBuilder;
use App\Services\Coach\ElevenLabsClient;
use App\Services\Coach\ElevenLabsWebhookVerifier;
use App\Services\Coach\PromptComposer;
use App\Services\Coach\PushSender;
use App\Services\Nutrition\AdaptiveTargetService;
use App\Services\Nutrition\TargetCalculator;
use App\Services\Nutrition\TrendService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // We ship our own personal_access_tokens migration (UUID tokenable ids).


        $this->app->singleton(TargetCalculator::class, fn() => TargetCalculator::fromConfig());
        $this->app->singleton(TrendService::class, fn() => new TrendService(config('fitness.trend.alpha')));
        $this->app->singleton(AdaptiveTargetService::class, fn($app) => new AdaptiveTargetService(
            $app->make(TargetCalculator::class),
            config('fitness.adaptive'),
            config('fitness.kcal_per_kg'),
        ));
        $this->app->bind(SocialTokenVerifier::class, JwksSocialVerifier::class);

        // VOICE-COACH-1: keep config out of the services so they stay easy to unit test.
        $this->app->singleton(AdherenceCalculator::class, fn () => new AdherenceCalculator(config('voice_coach.adherence', [])));
        $this->app->singleton(CoachContextBuilder::class, fn ($app) => new CoachContextBuilder(
            $app->make(AdherenceCalculator::class),
            config('voice_coach.context', []),
        ));
        $this->app->singleton(PromptComposer::class, fn () => new PromptComposer(config('voice_coach', [])));
        $this->app->singleton(ElevenLabsClient::class, fn () => new ElevenLabsClient(
            config('voice_coach.api_key'),
            config('voice_coach.agent_id'),
            (string) config('voice_coach.api_base', 'https://api.elevenlabs.io'),
            (int) config('voice_coach.signed_url_ttl_seconds', 900),
        ));
        $this->app->singleton(CallSlotCalculator::class, fn () => new CallSlotCalculator(
            (int) config('voice_coach.schedule.jitter_seconds', 120),
            (int) config('voice_coach.schedule.window_minutes', 10),
        ));
        $this->app->singleton(PushSender::class, fn () => new PushSender(config('voice_coach.push', [])));
        $this->app->singleton(ElevenLabsWebhookVerifier::class, fn () => new ElevenLabsWebhookVerifier(
            config('voice_coach.webhook_secret'),
            config('voice_coach.tools_secret'),
            (int) config('voice_coach.webhook_tolerance_seconds', 300),
        ));
    }

    public function boot(): void
    {
        RateLimiter::for('api', fn(Request $r) => Limit::perMinute(120)->by($r->user()?->id ?: $r->ip()));
        RateLimiter::for('auth', fn(Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('uploads', fn(Request $r) => Limit::perMinute(20)->by($r->user()?->id ?: $r->ip()));

        // "Call me now" is expensive (agent minutes). Limit by user per day; the
        // controller still reuses a live call so a double tap does not consume two.
        RateLimiter::for('voice-calls', fn(Request $r) => Limit::perDay(
            max(1, (int) config('voice_coach.call_rate_limit_per_day', 3)),
        )->by($r->user()?->id ?: $r->ip()));

        // The mobile app handles this link (deep link / universal link).
        ResetPassword::createUrlUsing(fn($user, string $token) => rtrim(config('app.url'), '/')
            . '/reset-password?token=' . $token . '&email=' . urlencode($user->getEmailForPasswordReset()));
    }
}
