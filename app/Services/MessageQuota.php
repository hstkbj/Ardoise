<?php

namespace App\Services;

use App\Models\Central\MessageUsage;
use App\Models\Central\Tenant;
use Illuminate\Support\Facades\Log;

/**
 * Quota mensuel de messages payants par école, fixé par le plan d'abonnement.
 *
 * Quota null = illimité ; 0 = canal sans envoi. Le message est « réservé » à l'instant où la
 * notification est mise en file : si le quota est atteint, le canal est simplement ignoré
 * (les autres canaux — application, e-mail, push — partent normalement).
 */
class MessageQuota
{
    /** @var array<string, string> canal => libellé */
    public const CHANNELS = ['sms' => 'SMS', 'whatsapp' => 'WhatsApp'];

    public function quota(Tenant $tenant, string $channel): ?int
    {
        $value = $tenant->plan?->{$channel.'_quota'};

        return $value === null ? null : (int) $value;
    }

    public function used(Tenant $tenant, string $channel, ?string $period = null): int
    {
        return (int) MessageUsage::where(['tenant_id' => $tenant->id, 'channel' => $channel, 'period' => $period ?? $this->period()])->value('count');
    }

    /** Consomme un message ; faux si le quota du mois est atteint. Atomique (pas de dépassement en concurrence). */
    public function consume(Tenant $tenant, string $channel): bool
    {
        $quota = $this->quota($tenant, $channel);
        $keys = ['tenant_id' => $tenant->id, 'channel' => $channel, 'period' => $this->period()];

        MessageUsage::query()->insertOrIgnore($keys + ['count' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $query = MessageUsage::where($keys);

        if ($quota !== null) {
            $query->where('count', '<', $quota);
        }

        if ($query->increment('count', 1, ['updated_at' => now()]) > 0) {
            return true;
        }

        Log::notice('Quota de messages atteint', ['tenant' => $tenant->code, 'channel' => $channel, 'quota' => $quota]);

        return false;
    }

    /** @return list<array{channel: string, label: string, used: int, quota: int|null, enabled: bool}> */
    public function summary(Tenant $tenant): array
    {
        return collect(self::CHANNELS)->map(fn (string $label, string $channel) => [
            'channel' => $channel,
            'label' => $label,
            'used' => $this->used($tenant, $channel),
            'quota' => $this->quota($tenant, $channel),
            'enabled' => $tenant->hasFeature($channel),
        ])->values()->all();
    }

    protected function period(): string
    {
        return now()->format('Y-m');
    }
}
