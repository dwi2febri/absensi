<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\AdminAccessSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminConfigurationController extends Controller
{
    public function update(Request $request, AdminAccessSettings $settings): RedirectResponse
    {
        abort_unless($request->user()->role === 'super_admin', 403);
        $roles = ['admin', 'admin_sdm', ...DB::table('admin_roles')->pluck('id')->map(fn ($id) => 'custom:'.$id)->all()];
        $section = $request->validate(['section' => ['required', Rule::in(['menus', 'approvals'])]])['section'];
        if ($section === 'menus') {
            $data = $request->validate(['role' => ['required', Rule::in($roles)], 'menus' => 'present|array|list', 'menus.*' => ['required', 'distinct', Rule::in(array_keys(AdminAccessSettings::MENUS))]]);
            $value = array_values(array_unique(['dashboard', ...$data['menus']]));
        } else {
            $targets = ['admin_sdm', ...array_values(array_filter($roles, fn ($role) => str_starts_with($role, 'custom:')))];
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
