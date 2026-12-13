<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use App\Models\Tenant\User;
use App\Services\Payments\FedaPay\FedaPayClient;
use App\Services\Payments\ManualPaymentGateway;
use App\Services\Payments\PaymentGateway;
use App\Services\Sms\AfricasTalkingSmsGateway;
use App\Services\Sms\HttpSmsGateway;
use App\Services\Sms\LogSmsGateway;
use App\Services\Sms\OrangeSmsGateway;
use App\Services\Sms\SmsGateway;
use App\Services\Sms\TwilioSmsGateway;
use App\Services\WhatsApp\LogWhatsAppGateway;
use App\Services\WhatsApp\TwilioWhatsAppGateway;
use App\Services\WhatsApp\WhatsAppGateway;
use App\Tenancy\QueueTenancy;
use App\Tenancy\TenantManager;
use App\Tenancy\TenantResolver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Une seule instance par requête : elle porte l'école connectée
        $this->app->singleton(TenantManager::class);
        $this->app->singleton(TenantResolver::class);

        // Paiement des frais sans FedaPay : demande transmise à la comptabilité
        $this->app->bind(PaymentGateway::class, ManualPaymentGateway::class);

        // FedaPay, compte de la plateforme (abonnements des écoles)
        $this->app->bind(FedaPayClient::class, fn () => FedaPayClient::platform());

        // Fournisseur SMS (SMS_DRIVER) ; « php artisan sms:test +229… » pour vérifier
        $this->app->singleton(SmsGateway::class, function () {
            $sender = (string) config('ardoise.sms.sender');

            return match (config('ardoise.sms.driver')) {
                'http' => new HttpSmsGateway((array) config('ardoise.sms.http'), $sender),
                'orange' => new OrangeSmsGateway((array) config('ardoise.sms.orange'), $sender),
                'twilio' => new TwilioSmsGateway((array) config('ardoise.sms.twilio'), $sender),
                'africastalking' => new AfricasTalkingSmsGateway((array) config('ardoise.sms.africastalking'), $sender),
                default => new LogSmsGateway,
            };
        });

        // Fournisseur WhatsApp (WHATSAPP_DRIVER)
        $this->app->singleton(WhatsAppGateway::class, fn () => match (config('ardoise.whatsapp.driver')) {
            'twilio' => new TwilioWhatsAppGateway((array) config('ardoise.whatsapp.twilio')),
            default => new LogWhatsAppGateway,
        });
    }

    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Liens générés (réinitialisation de mot de passe, fichiers…) toujours en https
        if (config('ardoise.force_https')) {
            URL::forceScheme('https');
        }

        // Notifications et e-mails en file : la tâche emporte l'école concernée
        QueueTenancy::register();

        /*
         * RBAC : « students.view », « grades.publish »…
         * L'administrateur de l'école a tous les droits ; les autres rôles
         * ont les permissions qui leur sont attribuées dans /admin/roles.
         */
        Gate::before(function ($user, string $ability) {
            if (! $user instanceof User || ! str_contains($ability, '.')) {
                return null;
            }

            return $user->hasPermission($ability) ? true : null;
        });

        // Connexion par code parent : 5 essais/minute et 30/heure par adresse IP
        RateLimiter::for('parent-code', fn (Request $request) => [
            Limit::perMinute(5)->by('code-min:'.$request->ip()),
            Limit::perHour(30)->by('code-hour:'.$request->ip()),
        ]);

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by('login:'.$request->ip()),
            Limit::perMinute(5)->by('login-id:'.strtolower((string) $request->input('login')).'|'.$request->ip()),
        ]);

        // 2e étape de connexion : chaque défi est en plus limité à 5 essais (TwoFactorChallenge)
        RateLimiter::for('two-factor', fn (Request $request) => Limit::perMinute(10)->by('2fa:'.$request->ip()));

        // Formulaires publics (démo, lettre d'information) : 5 par minute et 20 par heure et par adresse IP
        RateLimiter::for('public-forms', fn (Request $request) => [
            Limit::perMinute(5)->by('forms-min:'.$request->ip()),
            Limit::perHour(20)->by('forms-hour:'.$request->ip()),
        ]);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by($request->user()?->getAuthIdentifier().'|'.$request->ip()));

        ResetPassword::createUrlUsing(function ($user, string $token) {
            $base = request()->getSchemeAndHttpHost();

            return $base.'/reset-password?token='.$token.'&login='.urlencode($user->email);
        });
    }
}
