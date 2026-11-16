<?php

namespace App\Http\Controllers;

use App\Events\LoginEvent;
use App\Http\Resources\ProfileResource;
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
        $request->validate(['voip_token' => 'nullable|string|max:255']);

        $user = Auth::user();

        $fcmToken = $request->input('firebase_token');
        $deviceId = $request->input('device_id');
        $voipToken = $request->input('voip_token');

        // Update the user's firebase token.
        $user->update(['firebase_token' => $fcmToken, 'voip_token' => $voipToken]);

        // Remove the tokens from any user that currently has them to prevent duplicates.
        User::whereNot('id', $user->id)
            ->where(function ($query) use ($fcmToken, $voipToken) {
                $query->where('firebase_token', $fcmToken);

                if ($voipToken) {
                    $query->orWhere('voip_token', $voipToken);
                }
            })
            ->update(['firebase_token' => null, 'voip_token' => null]);

        // Delete the existing device tokens with the same FCM token or device ID in the therapist service to prevent duplicates.
        try {
            Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                ->delete(env('THERAPIST_SERVICE_URL') . '/auth/delete-firebase-token', [
                    'firebase_token' => $fcmToken,
                    'device_id' => $deviceId,
                    'voip_token' => $voipToken,
                ]);
        } catch (Exception $e) {
            Log::error('Error deleting existing device tokens', ['error' => $e->getMessage()]);
        }

        return ['success' => true, 'data' => ['firebase_token' => $request->input('firebase_token')]];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function deleteFirebaseToken(Request $request)
    {
        $fcmToken = $request->input('firebase_token');
        $voipToken = $request->input('voip_token');

        // The VoIP token belongs to the same device as the FCM token, so it goes with it.
        User::where('firebase_token', $fcmToken)->update(['firebase_token' => null, 'voip_token' => null]);

        if ($voipToken) {
            User::where('voip_token', $voipToken)->update(['firebase_token' => null, 'voip_token' => null]);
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
