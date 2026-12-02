<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_employee_pwa_and_admin_have_separate_entry_points(): void
    {
        $this->get('/')->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8');
        $this->get('/absen')->assertRedirect('/');
        $this->get('/admin')->assertRedirect('/login');
    }
}
