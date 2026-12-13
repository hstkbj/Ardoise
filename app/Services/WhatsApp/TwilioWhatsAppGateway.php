<?php

namespace App\Services\WhatsApp;

use App\Support\Phone;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp via Twilio (API officielle).
 *
 *   WHATSAPP_DRIVER=twilio
 *   WHATSAPP_TWILIO_SID=AC…  WHATSAPP_TWILIO_TOKEN=…
 *   WHATSAPP_TWILIO_FROM=+14155238886   (numéro WhatsApp Twilio, sans « whatsapp: »)
 *
 * Hors fenêtre de 24 h, WhatsApp n'accepte que des modèles de message approuvés par Meta.
 */
class TwilioWhatsAppGateway implements WhatsAppGateway
{
    /** @param  array<string, mixed>  $config */
    public function __construct(protected array $config) {}

    public function send(string $to, string $message): bool
    {
        if (blank($this->config['sid'] ?? null) || blank($this->config['token'] ?? null) || blank($this->config['from'] ?? null)) {
            Log::warning('[WhatsApp] configuration Twilio incomplète, message non envoyé.');

            return false;
        }

        try {
            $response = Http::timeout(15)->asForm()->acceptJson()
                ->withBasicAuth((string) $this->config['sid'], (string) $this->config['token'])
                ->post('https://api.twilio.com/2010-04-01/Accounts/'.$this->config['sid'].'/Messages.json', [
                    'From' => 'whatsapp:'.$this->config['from'],
                    'To' => 'whatsapp:'.$this->international($to),
                    'Body' => $message,
                ]);

            if (! $response->successful()) {
                Log::warning('[WhatsApp] message refusé par le fournisseur', ['status' => $response->status()]);
            }

            return $response->successful();
        } catch (Throwable $e) {
            Log::error('[WhatsApp] échec : '.$e->getMessage());

            return false;
        }
    }

    protected function international(string $phone): string
    {
        $normalized = (string) Phone::normalize($phone);

        if (str_starts_with($normalized, '+')) {
            return $normalized;
        }

        if (str_starts_with($normalized, '00')) {
            return '+'.substr($normalized, 2);
        }

        $country = ltrim((string) config('ardoise.whatsapp.default_country_code'), '+');

        return $country !== '' ? '+'.$country.$normalized : $normalized;
    }
}
