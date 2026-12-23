<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_employee_pwa_and_admin_have_separate_entry_points(): void
    {
        $version = hash_file('sha256', public_path('absen/main.dart.js'));
        $this->get('/')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
            ->assertSee('window.ruangHadirBuild = "'.$version.'"', false)
            ->assertSee('flutter_bootstrap.js?v='.$version, false);
        $this->get('/absen')->assertRedirect('/');
        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_pwa_worker_is_public_and_bypasses_static_asset_cache(): void
    {
        $this->get('/pwa/service-worker?v=offline-v2')->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=UTF-8')
            ->assertHeader('Cache-Control', 'must-revalidate, no-cache, no-store, private')
            ->assertHeader('Service-Worker-Allowed', '/')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertSee('Koneksi terputus', false)->assertSee('Periksa koneksi jaringan Anda, lalu coba lagi.', false);
        $this->get('/')->assertOk()->assertSee('/pwa/service-worker?v=offline-v2', false)
            ->assertSee("updateViaCache: 'none'", false);
    }
}
