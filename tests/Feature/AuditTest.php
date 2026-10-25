<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_secrets_are_redacted_at_any_depth_but_ordinary_values_survive(): void
    {
        $clean = Audit::sanitize([
            'email' => 'a@b.test',
            'password' => 'hunter2',
            'new_password' => 'x',
            'currentPassword' => 'y',
            'nested' => ['access_token' => 't', 'refreshToken' => 'r', 'role' => 'Ops', 'list' => [['client_secret' => 's', 'name' => 'n']]],
            'Authorization' => 'Bearer abc',
        ]);

        $this->assertSame('a@b.test', $clean['email']);
        $this->assertSame('[redacted]', $clean['password']);
        $this->assertSame('[redacted]', $clean['new_password']);
        $this->assertSame('[redacted]', $clean['currentPassword']);
        $this->assertSame('[redacted]', $clean['Authorization']);
        $this->assertSame('[redacted]', $clean['nested']['access_token']);
        $this->assertSame('[redacted]', $clean['nested']['refreshToken']);
        $this->assertSame('Ops', $clean['nested']['role']);
        $this->assertSame('[redacted]', $clean['nested']['list'][0]['client_secret']);
        $this->assertSame('n', $clean['nested']['list'][0]['name']);
    }

    public function test_a_recorded_row_never_contains_the_secret_and_carries_address_and_browser(): void
    {
        $user = User::factory()->create(['role' => 'Admin']);

        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0.0.0 Safari/537.36'])
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);

        $activity = Audit::record(Audit::ADMIN, 'user.updated', 'Updated a user', $user, ['password' => 'hunter2', 'role' => ['old' => 'Ops', 'new' => 'Admin']], $user);

        $this->assertNotNull($activity);
        $row = Activity::findOrFail($activity->id);
        $this->assertSame('admin', $row->log_name);
        $this->assertSame('user.updated', $row->event);
        $this->assertSame($user->id, $row->causer_id);
        $this->assertStringNotContainsString('hunter2', json_encode($row->getAttributes()));
        $this->assertSame('[redacted]', $row->properties['password']);
        $this->assertSame('Admin', $row->properties['role']['new']);
        $this->assertNotNull($row->ip_address, 'the address of the request is stamped on the row');
    }

    public function test_rows_written_by_a_model_trait_get_the_request_context_too(): void
    {
        $this->actingAsApi(User::factory()->create(['role' => 'Ops']));

        $this->withHeaders(['User-Agent' => 'AuditAgent/1.0'])
            ->postJson('/api/v1/clients', ['name' => 'Context Test Client'])->assertCreated();

        $row = Activity::where('subject_type', Client::class)->latest('id')->firstOrFail();
        $this->assertSame('data', $row->log_name);
        $this->assertSame('AuditAgent/1.0', $row->user_agent);
        $this->assertNotNull($row->ip_address);
    }

    private function actingAsApi(User $user): void
    {
        Passport::actingAs($user);
    }
}
