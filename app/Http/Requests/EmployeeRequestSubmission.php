<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EmployeeRequestSubmission extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->active;
    }

    protected function prepareForValidation(): void
    {
        if ($this->isMethod('post') && $this->is('api/v1/reimbursements')) {
            $this->merge(['type' => 'klaim']);
        }
    }

    public function rules(): array
    {
        if ($this->isMethod('get')) {
            return ['type' => 'nullable|in:cuti,sakit,izin,lembur,klaim,koreksi',
                'status' => 'nullable|in:submitted,approved,rejected,cancelled',
                'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from'];
        }

        $type = $this->input('type');
        $fileTypes = 'pdf,jpg,jpeg,png,xlsx,xls,docx,doc,csv,txt,ppt,pptx';
        $clockFormat = $this->filled('details.session_id') ? 'date' : 'date_format:Y-m-d\TH:i:sP';

        return ['type' => 'required|in:cuti,sakit,izin,lembur,klaim,koreksi', 'start_date' => 'required|date_format:Y-m-d', 'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date|before_or_equal:'.now()->addYears(2)->toDateString(), 'reason' => 'required|string|max:'.(in_array($type, ['cuti', 'koreksi'], true) ? 200 : 2000), 'duration' => 'nullable|integer|min:1|max:1440', 'amount' => 'nullable|numeric|min:1|max:999999999999', 'details' => 'nullable|array', 'attachment' => 'nullable|required_if:type,sakit,klaim|file|mimes:'.($type === 'sakit' ? 'pdf' : 'pdf,jpg,jpeg,png').'|max:'.(in_array($type, ['cuti', 'koreksi'], true) ? 10240 : 5120), 'details.duration_mode' => 'nullable|in:full_day,hours', 'details.start_time' => 'required_if:details.duration_mode,hours|date_format:H:i', 'details.end_time' => 'required_if:details.duration_mode,hours|date_format:H:i|after:details.start_time',
            'details.leave_type_id' => 'sometimes|required|integer|min:1|prohibited_unless:type,cuti',
            'attachments' => 'sometimes|array|list|max:5|prohibited_unless:type,koreksi|prohibits:attachment',
            'attachments.*' => ['required', 'file', 'max:10240', 'mimes:'.$fileTypes, 'extensions:'.$fileTypes],
            ...($type === 'koreksi' ? [
                'details.session_id' => 'nullable|integer|prohibits:details.adjust_recorded_clock',
                'details.adjust_recorded_clock' => 'sometimes|required|in:in,out',
                'details.proposed_check_in' => 'nullable|required_with:details.session_id|'.$clockFormat,
                'details.proposed_check_out' => 'nullable|'.$clockFormat,
            ] : []),
        ];
    }
}
