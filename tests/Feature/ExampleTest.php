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
}
