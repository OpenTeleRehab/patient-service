<?php

namespace App\Http\Requests;

class UpdatePatientRequest extends PatientRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // May be left out, but not emptied.
            'phone' => 'sometimes|required|string|max:255',
            'location' => 'nullable|string|max:255',
            'language_id' => 'nullable|integer',
        ];
    }
}
