<?php

namespace App\Services\WhatsApp;

interface WhatsAppGateway
{
    /** Envoie un message WhatsApp ; retourne vrai si le fournisseur l'a accepté. */
    public function send(string $to, string $message): bool;
}
