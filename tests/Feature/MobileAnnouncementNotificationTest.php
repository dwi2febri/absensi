<?php

namespace Tests\Feature;

use App\Jobs\PublishActivityNotifications;
use App\Jobs\SendPushNotification;
use App\Models\Announcement;
use App\Models\Employee;
use App\Models\User;
use App\Services\NotificationBroadcasts;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MobileAnnouncementNotificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_published_announcement_title_and_full_body_appear_in_existing_mobile_inbox_contract(): void
    {
        Queue::fake([PublishActivityNotifications::class, SendPushNotification::class]);
        $admin = User::factory()->create(['role' => 'super_admin']);
        $employee = Employee::factory()->create();
        $body = "Rapat koordinasi dimulai pukul 08.00 WIB.\nSeluruh pegawai diminta hadir tepat waktu.";
        $this->actingAs($admin)->post('/admin/announcements', ['title' => 'Rapat awal tahun', 'body' => $body, 'office_id' => $employee->office_id])->assertRedirect()->assertSessionHasNoErrors();
        $publicationId = (int) DB::table('notification_broadcasts')->value('id');
        (new PublishActivityNotifications($publicationId))->handle(app(NotificationBroadcasts::class));
        $user = User::findOrFail($employee->user_id);
        $this->app['auth']->forgetGuards();
        $response = $this->withToken($user->createToken('mobile')->plainTextToken)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.title', 'Rapat awal tahun')->assertJsonPath('data.0.body', $body)
            ->assertJsonPath('data.0.event_type', 'announcement.published')->assertJsonPath('data.0.read_at', null);
        $id = $response->json('data.0.id');
        $this->assertStringEndsWith('+00:00', $response->json('data.0.created_at'));
        $this->assertDatabaseHas('notifications', ['id' => $id, 'title' => 'Pengumuman baru', 'body' => 'Ada informasi baru untuk Anda. Buka SEMAR untuk melihat detail.']);
        $this->postJson('/api/v1/notifications/'.$id.'/read')->assertNoContent();
        $this->getJson('/api/v1/notifications')->assertJsonPath('data.0.body', $body);
    }

    public function test_announcement_content_is_hidden_after_recipient_changes_office_or_source_is_deleted(): void
    {
        $employee = Employee::factory()->create();
        $other = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $announcement = Announcement::create(['title' => 'Judul privat kantor', 'body' => 'Isi privat kantor', 'office_id' => $employee->office_id, 'created_by' => User::factory()->create()->id]);
        $id = DB::table('notifications')->insertGetId(['user_id' => $user->id, 'title' => 'Pengumuman baru', 'body' => 'Informasi', 'subject_type' => 'announcement', 'subject_id' => $announcement->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->withToken($user->createToken('mobile')->plainTextToken)->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('data.0.body', 'Isi privat kantor');
        $employee->update(['office_id' => $other->office_id]);
        $response = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('total', 0);
        $this->assertStringNotContainsString('Isi privat kantor', $response->getContent());
        $this->assertStringNotContainsString('Judul privat kantor', $response->getContent());
        $employee->update(['office_id' => $announcement->office_id]);
        $announcement->delete();
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('total', 0);
        $this->assertDatabaseHas('notifications', ['id' => $id]);
    }

    public function test_company_announcement_is_visible_and_unlinked_messages_are_not_guessed(): void
    {
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $announcement = Announcement::create(['title' => 'Informasi perusahaan', 'body' => 'Isi seluruh kantor', 'office_id' => null, 'created_by' => User::factory()->create()->id]);
        DB::table('notifications')->insert([
            ['user_id' => $user->id, 'title' => 'Pengumuman baru', 'body' => 'Pesan lama', 'subject_type' => null, 'subject_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => $user->id, 'title' => 'Pengumuman baru', 'body' => 'Informasi', 'subject_type' => 'announcement', 'subject_id' => $announcement->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->withToken($user->createToken('mobile')->plainTextToken)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonPath('data.0.title', 'Informasi perusahaan')->assertJsonPath('data.0.body', 'Isi seluruh kantor')
            ->assertJsonPath('data.1.body', 'Pesan lama');
        $employee->update(['active' => false]);
        $response = $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('total', 1)->assertJsonPath('data.0.body', 'Pesan lama');
        $this->assertStringNotContainsString('Isi seluruh kantor', $response->getContent());
    }

    public function test_unavailable_announcements_are_excluded_before_pagination_without_exposing_other_users_notifications(): void
    {
        $employee = Employee::factory()->create();
        $user = User::findOrFail($employee->user_id);
        $first = null;
        for ($index = 0; $index < 21; $index++) {
            $id = DB::table('notifications')->insertGetId(['user_id' => $user->id, 'title' => 'Keputusan pengajuan', 'body' => 'Disetujui', 'subject_type' => 'request', 'subject_id' => null, 'created_at' => now(), 'updated_at' => now()]);
            $first ??= $id;
        }
        $other = User::factory()->create();
        $announcement = Announcement::create(['title' => 'Kantor lain', 'body' => 'Privat', 'office_id' => Employee::factory()->create()->office_id, 'created_by' => $other->id]);
        for ($index = 0; $index < 25; $index++) {
            DB::table('notifications')->insert(['user_id' => $user->id, 'title' => 'Pengumuman baru', 'body' => 'Informasi', 'subject_type' => 'announcement', 'subject_id' => $index % 2 === 0 ? $announcement->id : null, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('notifications')->insert(['user_id' => $other->id, 'title' => 'Privat', 'body' => 'Milik pengguna lain', 'subject_type' => null, 'created_at' => now(), 'updated_at' => now()]);

        $this->withToken($user->createToken('mobile')->plainTextToken)->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonCount(20, 'data')->assertJsonPath('total', 21)->assertJsonPath('last_page', 2)
            ->assertJsonMissing(['body' => 'Milik pengguna lain'])->assertJsonMissing(['title' => 'Pengumuman baru']);
        $this->getJson('/api/v1/notifications?page=2')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('total', 21)->assertJsonPath('data.0.id', $first);
    }
}
