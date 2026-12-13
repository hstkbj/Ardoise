<?php

namespace App\Services\WhatsApp;

use Illuminate\Support\Facades\Log;

/** Développement : le message est écrit dans les journaux, rien n'est envoyé. */
class LogWhatsAppGateway implements WhatsAppGateway
{
    public function send(string $to, string $message): bool
    {
        Log::info('[WhatsApp] '.$to.' : '.$message);

        return true;
    }
}
