<?php

namespace App\Services\Npis;

use App\Models\Npis\Certificate;
use App\Models\Npis\CertificateAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Persists certificate portal access events without ever blocking the
 * participant's certificate request or download if logging fails.
 */
class CertificateAccessService
{
    public function record(Certificate $certificate, string $event, Request $request): void
    {
        $userAgent = $request->userAgent();

        try {
            if (! Schema::hasTable('npis_certificate_accesses')) {
                return;
            }

            CertificateAccess::create([
                'certificate_id' => $certificate->id,
                'registration_id' => $certificate->registration_id,
                'event' => $event,
                'ip' => $request->ip(),
                'user_agent' => $userAgent ? Str::limit($userAgent, 500, '') : null,
                'occurred_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Unable to record certificate access', [
                'certificate_id' => $certificate->id,
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
