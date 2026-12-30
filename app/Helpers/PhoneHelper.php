<?php

namespace App\Helpers;

use App\Exceptions\PhoneServiceException;
use App\Models\Forwarder;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * A patient signs in with their phone, which the patient app finds in the phone service: it is one patient's in any
 * patient service and organization. Resolve it from the container: app(PhoneHelper::class).
 */
class PhoneHelper
{
    const TIMEOUT_SECONDS = 10;

    // Longer than saving a patient takes, which calls several services one after the other.
    const LOCK_SECONDS = 180;
    const LOCK_WAIT_SECONDS = 10;

    /**
     * Runs the check of the phone and the save that follows it while no other request of this service saves a patient
     * with it, so two requests at once cannot both pass the check. The other country's service has its own locks.
     *
     * @param string $phone
     * @param callable $callback
     *
     * @return mixed What the callback returns.
     *
     * @throws \App\Exceptions\PhoneServiceException When another request holds the lock for too long.
     */
    public function withPhoneLock(string $phone, callable $callback)
    {
        $lock = Cache::lock('patient-phone:' . $phone, self::LOCK_SECONDS);

        try {
            $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException $e) {
            throw new PhoneServiceException('Timed out waiting for the lock of the phone', 0, $e);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether another patient signs in with the phone: of this service, of the other country's one, or of any
     * organization.
     *
     * @param \Illuminate\Http\Request $request
     * @param string $phone
     * @param int|null $patientId The patient being edited, of this service.
     *
     * @return bool
     *
     * @throws \App\Exceptions\PhoneServiceException When another service cannot tell.
     */
    public function isTakenByAnotherPatient(Request $request, string $phone, ?int $patientId = null): bool
    {
        if ($this->countInThisService($phone, $patientId) > 0) {
            return true;
        }

        // The other services were checked when the patient was given this phone.
        if ($patientId && $this->isPhoneOf($patientId, $phone)) {
            return false;
        }

        return $this->countInOtherPatientService($request, $phone) > 0 || $this->isInPhoneService($phone);
    }

    /**
     * @param string $phone
     * @param int|null $exceptPatientId
     *
     * @return int
     */
    public function countInThisService(string $phone, ?int $exceptPatientId = null): int
    {
        return User::where('phone', $phone)
            ->when($exceptPatientId, fn ($query) => $query->where('id', '!=', $exceptPatientId))
            ->count();
    }

    /**
     * @param int $patientId
     * @param string $phone
     *
     * @return bool
     */
    public function isPhoneOf(int $patientId, string $phone): bool
    {
        return User::where('id', $patientId)->where('phone', $phone)->exists();
    }

    /**
     * Saves the patient, moving their phone in the phone service first when it changes: a new phone ends their
     * sessions, so they must be able to sign in with it. The phone service gets the old phone back when saving fails.
     *
     * @param \App\Models\User $user
     * @param array $data
     *
     * @return void
     *
     * @throws \App\Exceptions\PhoneServiceException When the phone service cannot take the new phone; nothing is saved.
     */
    public function updatePatient(User $user, array $data): void
    {
        $oldPhone = (string) $user->phone;
        $newPhone = $data['phone'] ?? null;
        $phoneChanged = $newPhone !== null && $newPhone !== $oldPhone;

        if ($phoneChanged) {
            $this->moveInPhoneService($user, $oldPhone, $newPhone);
        }

        try {
            $user->update($data);
        } catch (\Throwable $e) {
            if ($phoneChanged) {
                try {
                    $this->moveInPhoneService($user, $newPhone, $oldPhone);
                } catch (PhoneServiceException $revertException) {
                    Log::error('Cannot give the phone service back the old phone of a patient', [
                        'patient_id' => $user->id,
                        'error' => $revertException->getMessage(),
                    ]);
                }
            }

            throw $e;
        }
    }

    /**
     * @param \App\Models\User $user
     * @param string $phone
     * @param array $organization As the global admin service gives it.
     *
     * @return void
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    public function addToPhoneService(User $user, string $phone, array $organization): void
    {
        $response = $this->send(fn () => Http::timeout(self::TIMEOUT_SECONDS)->post(env('PHONE_SERVICE_URL') . '/phone', [
            'phone' => $phone,
            'org_name' => $organization['name'],
            'patient_api_url' => env('PHONE_SERVICE_PATIENT_API_URL'),
            'admin_api_url' => env('PHONE_SERVICE_ADMIN_API_URL'),
            'therapist_api_url' => env('PHONE_SERVICE_THERAPIST_API_URL'),
            'chat_api_url' => env('PHONE_SERVICE_CHAT_API_URL'),
            'chat_websocket_url' => env('PHONE_SERVICE_CHAT_WEBSOCKET_URL'),
            'clinic_id' => $user->phc_service_id ?: $user->clinic_id,
            'service_type' => $user->phc_service_id ? User::PHC_SERVICE : User::REHAB_SERVICE,
            'sub_domain' => $organization['sub_domain_name'],
        ]), 'add the phone to the phone service');

        if (!$response->successful()) {
            throw new PhoneServiceException('Cannot add the phone to the phone service: ' . $response->status());
        }
    }

    /**
     * Moves the patient's entry in the phone service from one phone to the other, adding it when it is not there:
     * a patient added before the phone service, or whose adding failed, could not sign in otherwise.
     *
     * @param \App\Models\User $user
     * @param string $fromPhone
     * @param string $toPhone
     *
     * @return void
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    public function moveInPhoneService(User $user, string $fromPhone, string $toPhone): void
    {
        $response = $this->send(fn () => Http::timeout(self::TIMEOUT_SECONDS)->get(env('PHONE_SERVICE_URL') . '/get-phone-by-org', [
            'sub_domain' => env('APP_NAME'),
            'phone' => $fromPhone,
        ]), 'find the phone in the phone service');

        if (!$response->successful()) {
            throw new PhoneServiceException('Cannot find the phone in the phone service: ' . $response->status());
        }

        $entry = $response->json('data');

        if (!$entry) {
            $this->addToPhoneService($user, $toPhone, $this->getOrganization());

            return;
        }

        $response = $this->send(fn () => Http::timeout(self::TIMEOUT_SECONDS)->put(env('PHONE_SERVICE_URL') . '/phone/' . $entry['id'], [
            'phone' => $toPhone,
        ]), 'update the phone in the phone service');

        if (!$response->successful()) {
            throw new PhoneServiceException('Cannot update the phone in the phone service: ' . $response->status());
        }
    }

    /**
     * Takes the phone out of the phone service: the patient app would otherwise still find a patient by it, and the
     * number would stay taken. Nothing to do when it is not there.
     *
     * @param string $phone
     *
     * @return void
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    public function removeFromPhoneService(string $phone): void
    {
        if ($phone === '') {
            return;
        }

        $response = $this->send(fn () => Http::timeout(self::TIMEOUT_SECONDS)->get(env('PHONE_SERVICE_URL') . '/get-phone-by-org', [
            'sub_domain' => env('APP_NAME'),
            'phone' => $phone,
        ]), 'find the phone in the phone service');

        if (!$response->successful()) {
            throw new PhoneServiceException('Cannot find the phone in the phone service: ' . $response->status());
        }

        $entry = $response->json('data');

        if (!$entry) {
            return;
        }

        $response = $this->send(fn () => Http::timeout(self::TIMEOUT_SECONDS)->delete(env('PHONE_SERVICE_URL') . '/phone/' . $entry['id']), 'remove the phone from the phone service');

        // Gone already, removed meanwhile by another request
        if (!$response->successful() && !$response->notFound()) {
            throw new PhoneServiceException('Cannot remove the phone from the phone service: ' . $response->status());
        }
    }

    /**
     * @return array
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    public function getOrganization(): array
    {
        $response = $this->send(fn () => Http::withToken(Forwarder::getAccessToken(Forwarder::GADMIN_SERVICE))
            ->timeout(self::TIMEOUT_SECONDS)
            ->get(env('GADMIN_SERVICE_URL') . '/get-organization', ['sub_domain' => env('APP_NAME')]), 'get the organization');

        if (!$response->successful() || !$response->json()) {
            throw new PhoneServiceException('Cannot get the organization: ' . $response->status());
        }

        return $response->json();
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param string $phone
     *
     * @return int
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    private function countInOtherPatientService(Request $request, string $phone): int
    {
        if (!PatientServiceHelper::hasOther()) {
            return 0;
        }

        $otherCountry = PatientServiceHelper::otherCountry($request);

        $response = $this->send(fn () => Http::withToken((string) Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $otherCountry))
            ->withHeaders($otherCountry ? ['country' => $otherCountry] : [])
            ->timeout(self::TIMEOUT_SECONDS)
            ->get(env('PATIENT_SERVICE_URL') . '/patient/count/by-phone-number', ['phone' => $phone]), 'count the phone in the other patient service');

        if (!$response->successful()) {
            throw new PhoneServiceException('Cannot count the phone in the other patient service: ' . $response->status());
        }

        return (int) $response->json();
    }

    /**
     * Whether the patient app finds a patient of any organization by the phone, as it does at sign in.
     *
     * @param string $phone
     *
     * @return bool
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    private function isInPhoneService(string $phone): bool
    {
        $response = $this->send(fn () => Http::acceptJson()->timeout(self::TIMEOUT_SECONDS)
            ->get(env('PHONE_SERVICE_URL') . '/get-phone', ['phone' => $phone]), 'find the phone in the phone service');

        if ($response->successful()) {
            return true;
        }

        // Its 404 of a phone no patient has: one of a wrong route or host must not pass for it.
        if ($response->notFound() && str_contains((string) $response->json('message'), 'No query results for model')) {
            return false;
        }

        throw new PhoneServiceException('Cannot find the phone in the phone service: ' . $response->status());
    }

    /**
     * @param callable $request
     * @param string $action
     *
     * @return \Illuminate\Http\Client\Response
     *
     * @throws \App\Exceptions\PhoneServiceException
     */
    private function send(callable $request, string $action): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw new PhoneServiceException('Cannot ' . $action . ': ' . $e->getMessage(), 0, $e);
        }
    }
}
