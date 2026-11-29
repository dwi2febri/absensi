<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\ReportWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class GenerateReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $exportId) {}

    public function handle(ReportWriter $writer): void
    {
        $export = DB::table('report_exports')->find($this->exportId);
        if (! $export || $export->status !== 'pending') {
            return;
        }
        $user = User::findOrFail($export->user_id);
        if (! $user->active) {
            DB::table('report_exports')->where('id', $export->id)->update(['status' => 'failed']);

            return;
        }
        if (! DB::table('report_exports')->where('id', $export->id)->where('status', 'pending')->update(['status' => 'generating', 'updated_at' => now()])) {
            return;
        }
        $path = 'reports/'.$export->id.'.'.$export->format;
        Storage::disk('local')->makeDirectory('reports');
        $writer->write($user, json_decode($export->filters, true), $export->format, Storage::disk('local')->path($path));
        DB::table('report_exports')->where('id', $export->id)->update(['status' => 'ready', 'path' => $path, 'updated_at' => now()]);
    }

    public function failed(?\Throwable $exception): void
    {
        DB::table('report_exports')->where('id', $this->exportId)->update(['status' => 'failed', 'updated_at' => now()]);
    }
}
