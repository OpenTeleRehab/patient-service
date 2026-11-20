<?php

namespace App\Http\Controllers;

use App\Events\LoginEvent;
use App\Http\Resources\ProfileResource;
use App\Models\Device;
use App\Models\Forwarder;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity as ActivityLog;

class AuthController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|bool[]
     */
    public function addNewPinCode(Request $request)
    {
        $phone = $request->phone;
        $user = User::where('phone', $phone)
            ->where('otp_code', $request->otp_code)
            ->firstOrFail();

        // Accept terms of services and privacy policy.
        $data = ['term_and_condition_id' => $request->input('term_and_condition_id'), 'privacy_and_policy_id' => $request->input('privacy_and_policy_id')];

        // Update user language.
        if ($request->has('language')) {
            $data['language_id'] = $request->input('language');
        }

        $user->update($data);

        return $this->savePinCode($user, $request->pin);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|bool[]
     */
    public function changeNewPinCode(Request $request)
    {
        return $this->savePinCode(Auth::user(), $request->pin);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function login(Request $request)
    {
        try {
            if (RateLimiter::tooManyAttempts($this->throttleKey(), 10)) {
                return ['success' => false, 'message' => 'error.login.attempts'];
            }

            if ($request->has('email')) {
                $credentials = [
                    'email' => $request->email,
                    'password' => $request->pin,
                    'enabled' => 1,
                ];
            }

            if ($request->has('phone')) {
                $credentials = [
                    'phone' => $request->phone,
                    'password' => $request->pin,
                    'enabled' => 1,
                ];
            }

            if (Auth::attempt($credentials)) {
                /** @var User $user */
                $user = Auth::user();

                if ($user->email !== env('KEYCLOAK_BACKEND_USERNAME') && $user->phone) {
                    ActivityLog::create([
                        'log_name' => 'patient_service',
                        'attribute_changes' => [
                            'attributes' => ['identity' => $user->identity],
                        ],
                        'event' => 'login',
                        'subject_id' => $user->id,
                        'subject_type' => $user::class,
                        'causer_id' => $user->id,
                        'causer_type' => User::class,
                        'description' => 'login',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                // Clear login attempts.
                RateLimiter::clear($this->throttleKey());

                // Broadcast login event.
                event(new LoginEvent($request));

                $data = [
                    'profile' => new ProfileResource($user),
                    'token' => $user->createToken(config('auth.guards.api.tokenName'))->accessToken,
                ];

                return ['success' => true, 'data' => $data];
            } else {
                // Increment the counter for a given key for a given decay time.
                RateLimiter::hit($this->throttleKey(), 3600);

                return ['success' => false, 'message' => 'error.invalid_credentials'];
            }
        } catch (Exception $error) {
            // Not a credential rejection: 5xx so the app keeps its offline session
            Log::error($error->getMessage());
            return response()->json(['success' => false], 500);
        }
    }

    /**
     * @return bool[]
     */
    public function logout()
    {
        /** @var User $user */
        $user = Auth::user();
        $user->tokens()->delete();

        activity()
            ->withProperties(['user_id' => $user->id])
            ->useLog('patient_service')
            ->log('logout');

        return ['success' => true];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|bool[]
     */
    public function comparePinCode(Request $request)
    {
        /** @var \Illuminate\Contracts\Auth\Authenticatable $user */
        $user = Auth::user();
        if (Hash::check($request->pin, $user->getAuthPassword())) {
            return ['success' => true];
        }

        return ['success' => false, 'message' => 'error.invalid_pin'];
    }

    /**
     * @param \App\Models\User $user
     * @param string $pinCode
     *
     * @return array|bool[]
     */
    private function savePinCode(User $user, $pinCode)
    {
        if (strlen($pinCode) !== 4) {
            return ['success' => false, 'message' => 'error.invalid_pin_code'];
        }

        $user->update([
            'password' => Hash::make($pinCode),
        ]);

        // Always make sure old access token is cleared.
        $user->tokens()->delete();

        $token = $user->createToken(config('auth.guards.api.tokenName'))->accessToken;
        $data = [
            'profile' => new ProfileResource($user),
            'token' => $token,
        ];

        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function acceptTermCondition(Request $request)
    {
        $user = Auth::user();
        $user->update([
            'term_and_condition_id' => $request->input('term_and_condition_id'),
        ]);

        return ['success' => true, 'data' => ['token' => $request->bearerToken()]];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function acceptPrivacyPolicy(Request $request)
    {
        $user = Auth::user();
        $user->update([
            'privacy_and_policy_id' => $request->input('privacy_and_policy_id'),
        ]);

        return ['success' => true, 'data' => ['token' => $request->bearerToken()]];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function enableKidTheme(Request $request)
    {
        $user = Auth::user();
        $user->update([
            'kid_theme' => $request->input('kid_theme'),
        ]);

        return ['success' => true, 'data' => ['profile' => new ProfileResource($user)]];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function createFirebaseToken(Request $request)
    {
        $request->validate([
            'firebase_token' => 'required|string|max:255',
            'device_id' => 'nullable|string|max:255',
            'voip_token' => 'nullable|string|max:255',
        ]);

        $user = Auth::user();

        $fcmToken = $request->input('firebase_token');
        $deviceId = $request->input('device_id') ?: null;
        $voipToken = $request->input('voip_token') ?: null;

        // One record per device: by its id, or by its FCM token when the app couldn't read an id.
        $device = Device::updateOrCreate(
            $deviceId ? ['device_id' => $deviceId] : ['fcm_token' => $fcmToken, 'device_id' => null],
            ['user_id' => $user->id, 'fcm_token' => $fcmToken, 'voip_token' => $voipToken],
        );

        // The same token on another record is this device registered before (e.g. before it sent an id),
        // and another user's record with its VoIP token is this device signed in by someone else.
        Device::whereKeyNot($device->id)
            ->where(function ($query) use ($user, $fcmToken, $voipToken) {
                $query->where('fcm_token', $fcmToken);

                if ($voipToken) {
                    $query->orWhere(fn ($query) => $query->whereNot('user_id', $user->id)->where('voip_token', $voipToken));
                }
            })
            ->delete();

        // A device id can change (e.g. a reinstall) while the PushKit token stays: one device, one VoIP token.
        if ($voipToken) {
            Device::whereKeyNot($device->id)
                ->where('voip_token', $voipToken)
                ->update(['voip_token' => null]);
        }

        // Delete the existing device tokens with the same FCM token or device ID in the therapist service to prevent duplicates.
        try {
            Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                ->delete(env('THERAPIST_SERVICE_URL') . '/auth/delete-firebase-token', [
                    'firebase_token' => $fcmToken,
                    // Never null: the therapist service would match every device without an id.
                    'device_id' => (string) $deviceId,
                    'voip_token' => $voipToken,
                ]);
        } catch (Exception $e) {
            Log::error('Error deleting existing device tokens', ['error' => $e->getMessage()]);
        }

        $this->deleteDeviceFromOtherPatientService($request, $fcmToken, $deviceId, $voipToken);

        return ['success' => true, 'data' => ['firebase_token' => $fcmToken]];
    }

    /**
     * A patient switching between the main and the VN patient service keeps the device: it must only get the
     * pushes of the patient signed in on it now, so the other service drops it.
     *
     * @param \Illuminate\Http\Request $request
     * @param string $fcmToken
     * @param string|null $deviceId
     * @param string|null $voipToken
     *
     * @return void
     */
    private function deleteDeviceFromOtherPatientService(Request $request, string $fcmToken, ?string $deviceId, ?string $voipToken): void
    {
        // Not set where there is no VN patient service.
        if (!env('PATIENT_SERVICE_URL')) {
            return;
        }

        // Krakend sends a request to this service, the VN one, by the same header.
        $vnCountry = strtoupper(config('settings.vn_country_iso'));
        $isVn = strtoupper((string) $request->header('country')) === $vnCountry;
        $otherCountry = $isVn ? null : $vnCountry;

        try {
            $response = Http::withToken((string) Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $otherCountry))
                ->withHeaders($otherCountry ? ['country' => $otherCountry] : [])
                ->delete(env('PATIENT_SERVICE_URL') . '/auth/delete-firebase-token', [
                    'firebase_token' => $fcmToken,
                    'device_id' => (string) $deviceId,
                    'voip_token' => $voipToken,
                ]);

            if (!$response->successful()) {
                Log::error('Error deleting the device from the other patient service', ['status' => $response->status()]);
            }
        } catch (Exception $e) {
            Log::error('Error deleting the device from the other patient service', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Called by the therapist service when a device signs in there: it is no longer a patient's.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function deleteFirebaseToken(Request $request)
    {
        $fcmToken = $request->input('firebase_token');
        $deviceId = $request->input('device_id');
        $voipToken = $request->input('voip_token');

        if (filled($fcmToken) || filled($deviceId) || filled($voipToken)) {
            Device::where(function ($query) use ($fcmToken, $deviceId, $voipToken) {
                $query->when(filled($fcmToken), fn ($query) => $query->orWhere('fcm_token', $fcmToken))
                    ->when(filled($deviceId), fn ($query) => $query->orWhere('device_id', $deviceId))
                    ->when(filled($voipToken), fn ($query) => $query->orWhere('voip_token', $voipToken));
            })->delete();
        }

        return response()->json(['success' => true]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     *
     * @return string
     */
    private function throttleKey()
    {
        $username = request('email') ? request('email') : request('phone');

        return Str::lower($username) . '|' . request()->ip();
    }
}
