<?php

namespace App\Http\Requests;

class StorePatientRequest extends PatientRequest
{
    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'phone' => 'required|string|max:255',
            'location' => 'required|string|max:255',
        ];
    }
}
