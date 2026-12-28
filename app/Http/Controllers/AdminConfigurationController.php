<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\AdminAccessSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminConfigurationController extends Controller
{
    public function update(Request $request, AdminAccessSettings $settings): RedirectResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $roles = ['admin', 'admin_sdm', ...DB::table('admin_roles')->pluck('id')->map(fn ($id) => 'custom:'.$id)->all()];
        $section = $request->validate(['section' => ['required', Rule::in(['menus', 'approvals', 'approval_flows', 'approval_flow_status'])]])['section'];
        if ($section === 'approval_flow_status') {
            $data = $request->validate(['id' => 'required|string|max:64', 'active' => 'required|boolean']);
            $flow = $settings->values()['approval_flows'][$data['id']] ?? null;
            abort_if($flow === null, 404);
            $flow['active'] = $request->boolean('active');
            $settings->save('approval_flows', $flow, $data['id']);
            Access::audit($request->user(), 'approval-flow.status', $data['id'], ['active' => $flow['active']]);

            return back()->with('success', 'Alur approval '.($flow['active'] ? 'diaktifkan' : 'dinonaktifkan').'.');
        }
        if ($section === 'approval_flows') {
            $names = ['Admin SDM', 'Admin pemantau', 'Kantor Cabang', 'Kantor Wilayah', ...DB::table('admin_roles')->pluck('name')->all()];
            $data = $request->validate([
                'id' => 'nullable|string|max:64', 'name' => 'required|string|max:100',
                'applicant' => ['required', Rule::in(['branch_head', 'branch_staff', 'head_office', 'position'])],
                'position' => 'required_if:applicant,position|nullable|string|max:255',
                'steps' => 'required|array|list|min:1|max:8', 'steps.*' => ['required', 'string', 'distinct', Rule::in($names)],
                'active' => 'sometimes|boolean',
            ]);
            abort_if(! empty($data['id']) && ! isset($settings->values()['approval_flows'][$data['id']]), 404);
            if (end($data['steps']) !== 'Admin SDM') {
                throw ValidationException::withMessages(['steps' => 'Persetujuan akhir harus Admin SDM.']);
            }
            $id = $data['id'] ?? (string) Str::uuid();
            $active = $request->has('active') ? $request->boolean('active') : ($settings->values()['approval_flows'][$id]['active'] ?? false);
            $value = ['id' => $id, 'name' => $data['name'], 'applicant' => $data['applicant'], 'position' => $data['applicant'] === 'position' ? $data['position'] : null, 'steps' => $data['steps'], 'active' => $active];
            $settings->save('approval_flows', $value, $id);
            Access::audit($request->user(), 'approval-flow.save', $id, $value);

            return back()->with('success', 'Alur approval disimpan sebagai '.($active ? 'aktif' : 'nonaktif').'.');
        }
        if ($section === 'menus') {
            if ($request->has('menu_matrix')) {
                $data = $request->validate(['menu_matrix' => ['required', 'array:'.implode(',', $roles)], ...collect($roles)->mapWithKeys(fn ($role) => ['menu_matrix.'.$role => 'present|array|list', 'menu_matrix.'.$role.'.*' => ['required', 'distinct', Rule::in(array_keys(AdminAccessSettings::MENUS))]])->all()]);
                $value = array_map(fn ($menus) => array_values(array_unique(['dashboard', ...$menus])), $data['menu_matrix']);
                $settings->save('menus', $value);
                Access::audit($request->user(), 'admin-settings.update', 'menus', $value);

                return back()->with('success', 'Pengaturan menu berhasil disimpan.');
            }
            $data = $request->validate(['role' => ['required', Rule::in($roles)], 'menus' => 'present|array|list', 'menus.*' => ['required', 'distinct', Rule::in(array_keys(AdminAccessSettings::MENUS))]]);
            $value = array_values(array_unique(['dashboard', ...$data['menus']]));
        } else {
            $targets = ['admin_sdm'];
            $data = $request->validate(['approvals' => ['required', 'array:'.implode(',', array_keys(AdminAccessSettings::REQUESTS))], ...collect(AdminAccessSettings::REQUESTS)->mapWithKeys(fn ($label, $type) => ['approvals.'.$type => ['required', Rule::in($targets)]])->all()]);
            $value = $data['approvals'];
        }
        $settings->save($section, $value, $data['role'] ?? null);
        Access::audit($request->user(), 'admin-settings.update', $section, $value);

        return back()->with('success', 'Pengaturan berhasil disimpan.');
    }

    public function provision(Request $request, AdminAccessSettings $settings): RedirectResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $result = $settings->provisionOfficeAdmins('bkkjtg123');
        Access::audit($request->user(), 'office-admins.create', 'offices', $result);

        return back()->with('success', $result['created'].' akun kantor dibuat; '.$result['skipped'].' akun yang sudah ada dilewati.');
    }
}
