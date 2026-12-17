<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RequestAttachmentPreviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_images_and_pdfs_can_be_previewed_privately_and_still_downloaded(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $image = UploadedFile::fake()->image('bukti.jpg', 1000, 500)->getContent();
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF";
        $disk->put('requests/bukti.jpg', $image);
        $disk->put('requests/surat.pdf', $pdf);
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id,
            'approver_id' => $admin->id, 'type' => 'sakit', 'status' => 'submitted',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'duration' => 1, 'reason' => 'Istirahat',
            'attachment_path' => 'requests/surat.pdf', 'attachment_name' => 'ruang-hadir-upload-d9810ab411f4206f64b3d8fe3786169e.tmp',
            'attachments' => [['path' => 'requests/bukti.jpg', 'name' => 'bukti.jpg', 'size' => strlen($image)]],
        ]);
        $url = '/admin/requests/'.$request->id.'/attachment';
        $this->actingAs($admin);
        foreach ([$url => 'application/pdf', $url.'/0' => 'image/jpeg'] as $fileUrl => $mime) {
            $response = $this->get($fileUrl.'?preview=1')->assertOk()->assertHeader('Content-Type', $mime)
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringStartsWith('inline;', $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $name = 'semar-upload-d9810ab411f4206f64b3d8fe3786169e.pdf';
        $this->withoutVite()->get('/admin/requests?selected_request='.$request->id)
            ->assertOk()->assertInertia(fn ($page) => $page->where('data.rows.data.0.attachment_name', $name));
        $this->get($url)->assertDownload($name);
        $this->get($url.'/0')->assertDownload('bukti.jpg');
        $this->get($url.'/9?preview=1')->assertNotFound();
        $thumbnailUrl = $url.'/0?thumbnail=1';
        $thumbnail = $this->get($thumbnailUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'no-cache, private');
        $this->assertSame([480, 240], array_slice(getimagesizefromstring($thumbnail->getContent()), 0, 2));
        $conditional = ['If-None-Match' => $thumbnail->headers->get('ETag')];
        $this->get($thumbnailUrl, $conditional)->assertStatus(304);
        $this->get($url.'?thumbnail=1')->assertStatus(415);
        $this->actingAs(User::factory()->create(['role' => 'admin_sdm', 'all_offices' => false]))->get($url.'?preview=1')->assertForbidden();
        $this->get($thumbnailUrl, $conditional)->assertForbidden();
        $this->actingAs(User::findOrFail($employee->user_id))->get($url.'?preview=1')->assertForbidden();
    }

    public function test_unsupported_file_content_is_not_rendered_inline_even_with_pdf_filename(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $disk->put('requests/disguised.pdf', '<html><script>alert(1)</script></html>');
        $request = EmployeeRequest::create([
            'employee_id' => $employee->id, 'office_id' => $employee->office_id,
            'approver_id' => $admin->id, 'type' => 'sakit', 'status' => 'submitted',
            'start_date' => '2026-12-01', 'end_date' => '2026-12-01', 'duration' => 1, 'reason' => 'Istirahat',
            'attachment_path' => 'requests/disguised.pdf', 'attachment_name' => 'surat.pdf',
        ]);
        $url = '/admin/requests/'.$request->id.'/attachment';
        $this->actingAs($admin)->get($url.'?preview=1')->assertStatus(415);
        $this->get($url)->assertDownload('surat.pdf');
    }
}
