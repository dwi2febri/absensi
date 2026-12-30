<?php

namespace App\Http\Requests;

use App\Services\SemarDataApi;
use Illuminate\Foundation\Http\FormRequest;
use Laravel\Sanctum\PersonalAccessToken;

class DashboardApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->bearerToken() !== null
            && $this->user()?->currentAccessToken() instanceof PersonalAccessToken
            && in_array($this->user()?->role, ['super_admin', 'admin_sdm', 'admin'], true)
            && $this->user()->tokenCan(SemarDataApi::DASHBOARD_ABILITY);
    }

    public function rules(): array
    {
        return [
            'date' => 'sometimes|date_format:Y-m-d',
            'chart_period' => 'sometimes|in:daily,monthly,yearly',
            'branch_id' => 'nullable|integer', 'office_id' => 'nullable|integer|min:1',
        ];
    }
}
