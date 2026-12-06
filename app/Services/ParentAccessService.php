<?php

namespace App\Services;

use App\Models\Central\ParentAccessCode;
use App\Models\Tenant\ParentProfile;
use App\Support\AccessCode;
use RuntimeException;

/**
 * Codes d'accès des parents.
 *
 * - Le code en clair est conservé chiffré dans la base de l'école (réimpression de la fiche).
 * - La base centrale ne garde qu'une empreinte HMAC → retrouve l'école ET le parent
 *   à partir du seul code saisi dans l'application, sans exposer le code.
 */
class ParentAccessService
{
    public function issue(ParentProfile $parent): string
    {
        $tenant = tenant() ?? throw new RuntimeException('Aucune école connectée.');

        $this->revoke($parent);

        do {
            $code = AccessCode::generate(config('ardoise.parent_codes.length'), config('ardoise.parent_codes.alphabet'));
            $hash = AccessCode::hash($code, $this->key());
        } while (ParentAccessCode::where('code_hash', $hash)->exists());

        ParentAccessCode::create([
            'tenant_id' => $tenant->id,
            'parent_profile_id' => $parent->id,
            'code_hash' => $hash,
            'code_last4' => substr($code, -4),
        ]);

        $parent->forceFill(['access_code' => $code, 'access_code_generated_at' => now()])->save();

        return AccessCode::format($code, config('ardoise.parent_codes.group'));
    }

    /** Invalide le code actuel et déconnecte les appareils du parent. */
    public function revoke(ParentProfile $parent): void
    {
        if ($tenant = tenant()) {
            ParentAccessCode::where('tenant_id', $tenant->id)
                ->where('parent_profile_id', $parent->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
        }

        $parent->user?->tokens()->delete();
        $parent->user?->pushTokens()->delete();
    }

    /**
     * Expire tous les codes parents de l'école (changement d'année scolaire) : les parents sont déconnectés
     * et doivent reprendre un nouveau code auprès de l'établissement. Les codes en clair sont effacés,
     * pour qu'une fiche réimprimée ou une resynchronisation ne ressuscite pas un ancien code.
     *
     * @return int nombre de codes expirés
     */
    public function expireAll(string $reason = 'new_year'): int
    {
        $tenant = tenant() ?? throw new RuntimeException('Aucune école connectée.');

        $expired = ParentAccessCode::where('tenant_id', $tenant->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'revoked_reason' => $reason]);

        ParentProfile::with('user')->chunkById(200, function ($parents) {
            foreach ($parents as $parent) {
                $parent->user?->tokens()->delete();
                $parent->user?->pushTokens()->delete();
            }
        });

        ParentProfile::query()->update(['access_code' => null, 'access_code_generated_at' => null]);

        return $expired;
    }

    /** Code reconnu mais expiré avec une année scolaire : permet d'afficher un message précis au parent. */
    public function findExpired(string $input): ?ParentAccessCode
    {
        if (! AccessCode::isWellFormed($input, config('ardoise.parent_codes.length'))) {
            return null;
        }

        return ParentAccessCode::where('code_hash', AccessCode::hash($input, $this->key()))
            ->where('revoked_reason', 'new_year')
            ->first();
    }

    public function find(string $input): ?ParentAccessCode
    {
        if (! AccessCode::isWellFormed($input, config('ardoise.parent_codes.length'))) {
            return null;
        }

        return ParentAccessCode::with('tenant')
            ->where('code_hash', AccessCode::hash($input, $this->key()))
            ->whereNull('revoked_at')
            ->first();
    }

    public function formatted(ParentProfile $parent): ?string
    {
        return $parent->access_code ? AccessCode::format($parent->access_code, config('ardoise.parent_codes.group')) : null;
    }

    protected function key(): string
    {
        return (string) config('app.key');
    }
}
