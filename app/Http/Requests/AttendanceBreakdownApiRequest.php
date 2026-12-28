<?php

namespace App\Http\Requests;

use App\Services\AttendanceBreakdown;
use App\Services\SemarDataApi;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Laravel\Sanctum\PersonalAccessToken;

class AttendanceBreakdownApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->bearerToken() !== null
            && $this->user()?->currentAccessToken() instanceof PersonalAccessToken
            && in_array($this->user()?->role, ['super_admin', 'admin_sdm', 'admin'], true)
            && $this->user()->tokenCan(SemarDataApi::ABILITY);
    }

    public function rules(): array
    {
        return [
            'period_mode' => 'sometimes|in:month,range',
            'period_month' => 'exclude_if:period_mode,range|nullable|date_format:Y-m',
            'from' => 'exclude_unless:period_mode,range|required|date_format:Y-m-d',
            'to' => 'exclude_unless:period_mode,range|required|date_format:Y-m-d|after_or_equal:from',
            'branch_id' => 'nullable|integer', 'office_id' => 'nullable|integer|min:1',
            'employee_id' => 'nullable|integer|min:1', 'work_unit' => 'nullable|string|max:255', 'q' => 'nullable|string|max:100',
            'breakdown_code' => ['nullable', Rule::in(array_keys(AttendanceBreakdown::legend()))],
            'breakdown_codes' => 'sometimes|in:single,all',
            'page' => 'sometimes|integer|min:1|max:100000', 'per_page' => 'sometimes|integer|min:1|max:100',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->input('period_mode') !== 'range' || $validator->errors()->isNotEmpty()) {
                return;
            }
            if (CarbonImmutable::parse($this->input('from'))->diffInDays(CarbonImmutable::parse($this->input('to'))) + 1 > SemarDataApi::MAX_RANGE_DAYS) {
                $validator->errors()->add('to', 'Rentang maksimal '.SemarDataApi::MAX_RANGE_DAYS.' hari per permintaan.');
            }
        }];
    }
}
