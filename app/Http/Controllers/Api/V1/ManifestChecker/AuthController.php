<?php

namespace App\Http\Controllers\Api\V1\ManifestChecker;

use App\Http\Requests\Emf\ActivateOfficerRequest;
use App\Http\Requests\Emf\DeviceRegisterRequest;
use App\Http\Requests\Emf\DeviceVerifyRequest;
use App\Http\Requests\Emf\LoginRequest;
use App\Http\Requests\Emf\PasskeyAuthenticateRequest;
use App\Http\Requests\Emf\PasskeyRegisterRequest;
use App\Http\Requests\Emf\TwoFactorVerifyRequest;
use App\Models\Emf\Officer;
use App\Models\Emf\Passkey;
use App\Services\Emf\EmfAuthService;
use App\Services\Emf\EmfOfficerProvisioningService;
use App\Services\Emf\EmfPasskeyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends EmfApiController
{
    public function __construct(
        private readonly EmfAuthService $auth,
        private readonly EmfOfficerProvisioningService $provisioning,
        private readonly EmfPasskeyService $passkeys,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->auth->login(
            $request->filled('email') ? (string) $request->string('email') : null,
            $request->filled('serviceNumber') ? (string) $request->string('serviceNumber') : null,
            (string) $request->string('password'),
            $request,
        );

        if (($result['twoFactorRequired'] ?? false) === true) {
            return $this->success($result, 'Enter your authentication code to finish signing in.');
        }

        return $this->success($result, 'Signed in to the Manifest Checker.');
    }

    public function verifyTwoFactor(TwoFactorVerifyRequest $request): JsonResponse
    {
        return $this->success($this->auth->verifyTwoFactor(
            (string) $request->string('challengeToken'),
            (string) $request->string('code'),
            $request,
        ), 'Signed in to the Manifest Checker.');
    }

    public function registerDevice(DeviceRegisterRequest $request): JsonResponse
    {
        return $this->success($this->auth->registerDevice($this->officer($request), $request->validated(), $request), 'This device is registered for biometric sign-in.');
    }

    public function verifyDevice(DeviceVerifyRequest $request): JsonResponse
    {
        return $this->success($this->auth->verifyDevice(
            (string) $request->string('deviceId'),
            (string) $request->string('deviceToken'),
            $request,
        ), 'Device verified.');
    }

    public function renewSession(DeviceVerifyRequest $request): JsonResponse
    {
        return $this->success($this->auth->renewSession(
            (string) $request->string('deviceId'),
            (string) $request->string('deviceToken'),
            $request,
        ), 'Session renewed.');
    }

    public function passkeyRegistrationOptions(Request $request): JsonResponse
    {
        return $this->success($this->passkeys->registrationOptions($this->officer($request), $request), 'Passkey registration options.');
    }

    public function registerPasskey(PasskeyRegisterRequest $request): JsonResponse
    {
        return $this->success($this->passkeys->register($this->officer($request), $request->validated(), $request), 'Passkey registered.', 201);
    }

    public function passkeyAuthenticationOptions(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => ['nullable', 'email', 'max:255']]);

        return $this->success($this->passkeys->authenticationOptions($validated['email'] ?? null, $request), 'Passkey sign-in options.');
    }

    public function authenticatePasskey(PasskeyAuthenticateRequest $request): JsonResponse
    {
        return $this->success($this->passkeys->authenticate($request->validated(), $request), 'Signed in with a passkey.');
    }

    public function passkeys(Request $request): JsonResponse
    {
        return $this->success(['data' => $this->passkeys->listPasskeys($this->officer($request))], 'My passkeys.');
    }

    public function deletePasskey(Request $request, Passkey $passkey): JsonResponse
    {
        $this->passkeys->deletePasskey($this->officer($request), $passkey, $request);

        return $this->success(null, 'Passkey removed.');
    }

    public function activate(ActivateOfficerRequest $request): JsonResponse
    {
        $serviceNumber = $request->filled('serviceNumber')
            ? (string) $request->string('serviceNumber')
            : $this->serviceNumberForEmail((string) $request->string('email'));

        return $this->success($this->provisioning->activate(
            $serviceNumber,
            (string) $request->string('token'),
            (string) $request->string('password'),
            $request,
        ), 'Officer account activated.');
    }

    public function me(Request $request): JsonResponse
    {
        return $this->success($this->auth->officerContract($this->officer($request)), 'Officer profile.');
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout($this->officer($request), $request);

        return $this->success(null, 'Signed out.');
    }

    private function serviceNumberForEmail(string $email): string
    {
        $officer = Officer::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->first();

        return $officer instanceof Officer ? $officer->service_number : '';
    }
}
