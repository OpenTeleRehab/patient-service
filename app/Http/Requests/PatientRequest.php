<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * What creating and editing a patient have in common.
 */
abstract class PatientRequest extends FormRequest
{
    /**
     * Access is checked by the `role` and `verify.data.access` middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'gender' => 'required|in:male,female,other',
            'dial_code' => 'nullable|string|max:255',
            // Also refuses dates that don't exist, which PHP would move to the next month.
            'date_of_birth' => 'nullable|date_format:d/m/Y',
            'note' => 'nullable|string|max:255',
            'secondary_therapists' => 'nullable|array',
            'secondary_therapists.*' => 'integer',
            'supplementary_phc_workers' => 'nullable|array',
            'supplementary_phc_workers.*' => 'integer',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.required' => 'error.phone'];
    }

    /**
     * Always JSON: the therapist service forwards requests without an Accept header, which Laravel would redirect.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors(),
        ], 422));
    }
}
