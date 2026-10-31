<?php

namespace Tests\Integration;

use App\Models\Client;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\SignsInThroughPassport;

/**
 * activity_log.subject_id must hold a user's bigint id as well as a uuid. It was a uuid column: PostgreSQL refused
 * every audit row about a user (SQLSTATE 22P02) while SQLite accepted anything, so production answered 500 to
 * sign-ins with a green CI behind it.
 */
final class ActivityLogUserSubjectTest extends PostgresTestCase
{
    use RefreshDatabase, SignsInThroughPassport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparePassportClient();
    }

    /** The failure at its source: Audit::record() naming a user, with no HTTP request in between. */
    public function test_an_audit_row_can_name_a_user_as_its_subject(): void
    {
        $user = User::factory()->create();

        Audit::record(Audit::AUTH, 'login', 'Signed in', $user, [], $user);

        $this->assertDatabaseHas('activity_log', [
            'subject_type' => User::class,
            'subject_id' => (string) $user->id,
            'event' => 'login',
        ]);
    }

    /** Every LogsActivity model names a uuid record; the wider column must still find those rows. */
    public function test_rows_about_uuid_records_still_match_their_record(): void
    {
        $client = Client::create(['name' => 'Audit Subject Client']);

        $this->assertTrue(Activity::where('subject_type', Client::class)->where('subject_id', $client->id)->exists());
    }

    /** The production symptom: the right password got a 500, after its token had already been issued. */
    public function test_a_successful_sign_in_answers_ok_and_audits_the_user_as_its_subject(): void
    {
        $user = $this->makeUser();

        $this->signIn($user)->assertOk();

        $this->assertDatabaseHas('activity_log', [
            'log_name' => Audit::AUTH,
            'event' => 'login',
            'subject_type' => User::class,
            'subject_id' => (string) $user->id,
        ]);
    }

    /** A wrong password for a real account names that account as well, so it got a 500 instead of a 401. */
    public function test_a_failed_sign_in_of_an_existing_account_answers_unauthorized_and_audits_it(): void
    {
        $user = $this->makeUser();

        $this->signIn($user, [], [], 'wrong-password-123')->assertUnauthorized();

        $this->assertDatabaseHas('activity_log', [
            'log_name' => Audit::AUTH,
            'event' => 'login_failed',
            'subject_type' => User::class,
            'subject_id' => (string) $user->id,
        ]);
    }
}
