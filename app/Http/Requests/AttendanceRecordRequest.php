<?php

namespace App\Http\Requests;

use App\Services\FailedAccessAudit;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class AttendanceRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->active;
    }

    protected function failedValidation(Validator $validator): void
    {
        if (array_intersect(['latitude', 'longitude', 'accuracy_m', 'captured_at', 'is_mocked'], $validator->errors()->keys())) {
            FailedAccessAudit::location($this, $this->route('action'), 'LOCATION_INPUT_INVALID');
        }

        parent::failedValidation($validator);
    }

    public function rules(): array
    {
        return ['latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180', 'accuracy_m' => 'required|numeric|min:0', 'captured_at' => 'required|date', 'is_mocked' => 'sometimes|boolean', 'challenge_id' => 'required|uuid', 'device_id' => 'required|string|max:100', 'face_capture' => 'required|string|max:5000000'];
    }
}
