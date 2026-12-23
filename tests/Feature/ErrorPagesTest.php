<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ErrorPagesTest extends TestCase
{
    public function test_error_pages_keep_http_status_and_hide_exception_details(): void
    {
        config(['app.debug' => false]);
        foreach ([403, 404, 500, 502, 503, 504] as $code) {
            Route::get('/__test/error/'.$code, fn () => abort($code, 'Private exception details'));
            $this->get('/__test/error/'.$code)->assertStatus($code)->assertSee('semar-error-page', false)
                ->assertSee('SEMAR BKK Jateng')->assertDontSee('Private exception details')->assertHeader('Cache-Control', 'no-store, private');
            $this->getJson('/__test/error/'.$code)->assertStatus($code)->assertHeader('Content-Type', 'application/json');
        }
        $this->get('/__missing_semar_page')->assertNotFound()->assertSee('Halaman tidak ditemukan');
    }

    public function test_static_nginx_pages_and_offline_fallback_are_self_contained(): void
    {
        $this->artisan('app:build-error-pages')->assertSuccessful();
        foreach (['403', '404', '419', '500', '502', '503', '504', 'offline'] as $code) {
            $html = file_get_contents(public_path('errors/'.$code.'.html'));
            $this->assertStringContainsString('semar-error-page', $html);
            $this->assertStringContainsString('data:image/svg+xml;base64,', $html);
            $this->assertStringNotContainsString('http://', str_replace('http://www.w3.org/2000/svg', '', $html));
            $this->assertStringNotContainsString('@vite', $html);
        }
        $worker = file_get_contents(public_path('pwa-worker.js'));
        $this->assertStringContainsString('Koneksi terputus', $worker);
        $this->assertStringContainsString('Periksa koneksi jaringan Anda', $worker);
    }
}
