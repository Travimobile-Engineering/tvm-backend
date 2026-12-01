<?php

namespace App\Services\Emf;

use App\Exceptions\NpisApiException;
use App\Models\Emf\AuthChallenge;
use App\Models\Emf\Officer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmfAuthChallengeService
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{challenge: string, model: AuthChallenge}
     */
    public function create(
        string $type,
        ?Officer $officer,
        array $payload = [],
        int $ttlSeconds = 300,
        ?string $challenge = null,
        ?Request $request = null,
    ): array {
        $challenge ??= Str::random(48);

        $model = AuthChallenge::create([
            'id' => 'ach_'.Str::lower((string) Str::ulid()),
            'officer_id' => $officer?->id,
            'type' => $type,
            'token_hash' => hash('sha256', $challenge),
            'expires_at' => now()->addSeconds($ttlSeconds),
            'payload' => $payload,
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
        ]);

        return ['challenge' => $challenge, 'model' => $model];
    }

    public function find(string $challenge, string $type, ?Officer $officer = null): AuthChallenge
    {
        $model = AuthChallenge::query()
            ->where('token_hash', hash('sha256', $challenge))
            ->where('type', $type)
            ->first();

        if (! $model || $model->consumed_at !== null) {
            throw NpisApiException::make(422, 'INVALID_CHALLENGE', 'This sign-in challenge is invalid or has already been used.');
        }

        if ($model->expires_at->isPast()) {
            throw NpisApiException::make(410, 'CHALLENGE_EXPIRED', 'This sign-in challenge has expired. Start again.');
        }

        if ($officer !== null && $model->officer_id !== null && $model->officer_id !== $officer->id) {
            throw NpisApiException::make(422, 'INVALID_CHALLENGE', 'This sign-in challenge belongs to a different account.');
        }

        return $model;
    }

    public function consume(AuthChallenge $challenge): void
    {
        $challenge->forceFill(['consumed_at' => now()])->save();
    }

    public function recordFailedAttempt(AuthChallenge $challenge): void
    {
        DB::transaction(function () use ($challenge): void {
            $challenge->forceFill(['attempts' => $challenge->attempts + 1]);

            if ($challenge->attempts >= 5) {
                $challenge->forceFill(['consumed_at' => now()]);
            }

            $challenge->save();
        });
    }
}
