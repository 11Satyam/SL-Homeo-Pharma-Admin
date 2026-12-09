<?php

namespace Tests\Feature;

use App\Models\Distributor;
use App\Models\Doctor;
use App\Models\DoctorVisit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DoctorVisitTest extends TestCase
{
    use RefreshDatabase;

    private Distributor $distA;
    private Distributor $distB;
    private User $staffA;
    private User $staffA2;
    private User $staffB;
    private Doctor $docA;
    private Doctor $docB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->distA = Distributor::create(['business_name' => 'Alpha']);
        $this->distB = Distributor::create(['business_name' => 'Beta']);
        $mk = fn ($n, $d) => User::create(['name' => $n, 'email' => Str::slug($n).'@x.test', 'password' => 'secret-password', 'role' => 'staff', 'distributor_id' => $d->id]);
        $this->staffA = $mk('Ravi Kumar', $this->distA);
        $this->staffA2 = $mk('Asha Singh', $this->distA);
        $this->staffB = $mk('Mohan Lal', $this->distB);
        $this->docA = Doctor::create(['distributor_id' => $this->distA->id, 'name' => 'Mehta', 'phone' => '9876543210', 'area' => 'Hazratganj', 'specialization' => 'Homoeopath']);
        $this->docB = Doctor::create(['distributor_id' => $this->distB->id, 'name' => 'Verma']);
    }

    private function api(User $u, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $token = $u->createToken('t', ['field-app'], now()->addDay())->plainTextToken;

        return $this->json($method, '/api/app'.$uri, $data, $headers + ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$token]);
    }

    private function visit(User $u, array $data, ?string $key = null): TestResponse
    {
        return $this->api($u, 'POST', '/doctor-visits', $data + ['purpose' => 'Product detailing'], ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function gps(): array
    {
        return ['latitude' => 26.8467, 'longitude' => 80.9462, 'accuracy_m' => 12.5];
    }

    public function test_visit_with_gps_is_saved_and_visible_to_the_rep(): void
    {
        $r = $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'remarks' => 'Left samples of Arnica', 'address' => 'Hazratganj, Lucknow'] + $this->gps())
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'false')
            ->assertJsonPath('data.doctor.name', 'Mehta')->assertJsonPath('data.doctor.phone', '9876543210')
            ->assertJsonPath('data.staff.id', $this->staffA->id)->assertJsonPath('data.purpose', 'Product detailing')
            ->assertJsonPath('data.location.status', 'captured')->assertJsonPath('data.location.latitude', 26.8467)
            ->assertJsonPath('data.location.accuracy_m', 12.5)->assertJsonPath('data.location.source', 'device_reported')
            ->assertJsonPath('data.location.address', 'Hazratganj, Lucknow');
        $id = $r->json('data.id');
        $v = DoctorVisit::findOrFail($id);
        $this->assertSame([$this->distA->id, $this->staffA->id, 'Mehta'], [$v->distributor_id, $v->user_id, $v->doctor_name]);

        $this->api($this->staffA, 'GET', '/doctor-visits')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->api($this->staffA, 'GET', '/doctor-visits/'.$id)->assertOk();
        // Another rep, even of the same distributor, cannot read it; another distributor's doctor cannot be used.
        $this->api($this->staffA2, 'GET', '/doctor-visits/'.$id)->assertNotFound();
        $this->api($this->staffA2, 'GET', '/doctor-visits')->assertJsonCount(0, 'data');
        $this->visit($this->staffA, ['doctor_id' => $this->docB->id] + $this->gps())->assertUnprocessable()->assertJsonValidationErrors('doctor_id');
        $this->api($this->staffA, 'GET', '/doctors')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Mehta');
    }

    public function test_retry_and_double_submit_do_not_create_a_second_visit(): void
    {
        $key = (string) Str::uuid();
        $first = $this->visit($this->staffA, ['doctor_id' => $this->docA->id] + $this->gps(), $key)->assertCreated();
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id] + $this->gps(), $key)->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));
        // New key, same doctor, a minute later: a double tap / duplicate submission.
        $this->travel(1)->minutes();
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id] + $this->gps())->assertStatus(409)
            ->assertJsonPath('code', 'duplicate_visit')->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, DoctorVisit::count());
        // After the window it is a real new visit.
        $this->travel(15)->minutes();
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id] + $this->gps())->assertCreated();
        $this->assertSame(2, DoctorVisit::count());
    }

    public function test_location_denied_or_missing_is_refused_with_a_clear_message(): void
    {
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'location_status' => 'denied'])->assertUnprocessable()
            ->assertJsonPath('code', 'location_required')->assertJsonPath('message', fn ($m) => str_contains($m, 'Location permission is off'));
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id])->assertUnprocessable()
            ->assertJsonPath('code', 'location_required')->assertJsonPath('message', fn ($m) => str_contains($m, 'could not be found'));
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'latitude' => 0, 'longitude' => 0])->assertUnprocessable()->assertJsonPath('code', 'location_required');
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'latitude' => 26.8])->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->assertSame(0, DoctorVisit::count());
    }

    public function test_when_location_is_optional_the_visit_is_saved_and_flagged(): void
    {
        config(['fieldapp.visits.require_location' => false]);
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'location_status' => 'denied'])->assertCreated()
            ->assertJsonPath('data.location.status', 'denied')->assertJsonPath('data.location.latitude', null);
    }

    public function test_accuracy_limit_and_visit_time_rules(): void
    {
        config(['fieldapp.visits.max_accuracy_m' => 50]);
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'accuracy_m' => 900] + array_diff_key($this->gps(), ['accuracy_m' => 1]))
            ->assertUnprocessable()->assertJsonPath('code', 'location_inaccurate');
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'visited_at' => now()->addHour()->toIso8601String()] + $this->gps())
            ->assertUnprocessable()->assertJsonValidationErrors('visited_at');
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'visited_at' => now()->subDays(5)->toIso8601String()] + $this->gps())
            ->assertUnprocessable()->assertJsonValidationErrors('visited_at');
        // Captured offline two hours ago and sent now: the visit keeps the device time.
        $at = now()->subHours(2)->startOfMinute();
        $r = $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'visited_at' => $at->toIso8601String()] + $this->gps())->assertCreated();
        $this->assertTrue(DoctorVisit::find($r->json('data.id'))->visited_at->equalTo($at));
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'purpose' => 'Other'] + $this->gps())->assertUnprocessable()->assertJsonValidationErrors('remarks');
        $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'purpose' => 'Party'] + $this->gps())->assertUnprocessable()->assertJsonValidationErrors('purpose');
        $this->api($this->staffA, 'POST', '/doctor-visits', ['doctor_id' => $this->docA->id, 'purpose' => 'Product detailing'] + $this->gps())
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
    }

    public function test_new_doctor_on_the_visit_form_and_photo(): void
    {
        Storage::fake('local');
        $r = $this->visit($this->staffA, ['doctor_name' => 'Dr. Kapoor', 'doctor_phone' => '+91 99887 76655', 'doctor_area' => 'Gomti Nagar',
            'photo' => UploadedFile::fake()->image('clinic.jpg')] + $this->gps())->assertCreated()
            ->assertJsonPath('data.doctor.name', 'Kapoor')->assertJsonPath('data.doctor.phone', '9988776655')->assertJsonPath('data.has_photo', true);
        $doc = Doctor::where('name', 'Kapoor')->sole();
        $this->assertSame($this->distA->id, $doc->distributor_id);
        Storage::disk('local')->assertExists(DoctorVisit::find($r->json('data.id'))->photo_path);

        // Same phone later from another rep: the existing doctor is reused, not duplicated.
        $this->visit($this->staffA2, ['doctor_name' => 'Kapoor Sahab', 'doctor_phone' => '9988776655'] + $this->gps())->assertCreated()
            ->assertJsonPath('data.doctor.id', $doc->id);
        $this->api($this->staffA, 'POST', '/doctors', ['name' => 'Kapoor', 'phone' => '9988776655'])->assertStatus(409)->assertJsonPath('code', 'duplicate_doctor');
        $this->api($this->staffA, 'POST', '/doctors', ['name' => 'Gupta', 'phone' => '12'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->api($this->staffA, 'POST', '/doctors', ['name' => 'Gupta', 'specialization' => 'Paediatrics'])->assertCreated()->assertJsonPath('data.name', 'Gupta');
        $this->api($this->staffA, 'GET', '/doctor-visits/options')->assertOk()->assertJsonPath('data.require_location', true);
    }

    public function test_admin_panel_lists_filters_maps_and_scopes_visits(): void
    {
        Storage::fake('local');
        $this->travel(-3)->days();
        $old = $this->visit($this->staffA, ['doctor_id' => $this->docA->id, 'remarks' => 'Old visit'] + $this->gps())->assertCreated()->json('data.id');
        $this->travelBack();
        $new = $this->visit($this->staffA2, ['doctor_id' => $this->docA->id, 'photo' => UploadedFile::fake()->image('p.jpg')] + $this->gps())->assertCreated()->json('data.id');
        $other = $this->visit($this->staffB, ['doctor_id' => $this->docB->id] + $this->gps())->assertCreated()->json('data.id');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        $admin = User::create(['name' => 'Owner', 'email' => 'o@x.test', 'password' => 'secret-password', 'role' => 'admin']);
        $this->actingAs($admin)->get(route('erp.doctor-visits'))->assertOk()
            ->assertSee('Dr. Mehta')->assertSee('Dr. Verma')->assertSee('id="visit-map"', false)->assertSee('leaflet.js')
            ->assertSee('"lat":26.8467', false);
        $this->get(route('erp.doctor-visits', ['date' => today('Asia/Kolkata')->toDateString()]))->assertOk()->assertDontSee('Old visit');
        $this->get(route('erp.doctor-visits', ['from' => now()->subDays(5)->toDateString(), 'to' => now()->subDays(2)->toDateString()]))
            ->assertOk()->assertSee('Old visit')->assertDontSee('id="visit-'.$other.'"', false);
        $this->get(route('erp.doctor-visits', ['doctor_id' => $this->docA->id]))->assertOk()->assertSee('Visit history of Dr. Mehta')->assertSee('id="visit-'.$new.'"', false)->assertDontSee('id="visit-'.$other.'"', false);
        $this->get(route('erp.doctor-visits', ['user_id' => $this->staffB->id]))->assertOk()->assertSee('Visits by Mohan Lal')->assertDontSee('Ravi Kumar</a>', false);
        $this->get(route('erp.doctor-visits', ['tab' => 'doctors']))->assertOk()->assertSee('Dr. Mehta');
        $this->get(route('erp.doctor-visits', ['tab' => 'staff']))->assertOk()->assertSee('Asha Singh');
        $this->get(route('erp.doctor-visits.show', $old))->assertOk()->assertSee('Old visit')->assertSee('±13 m');
        $this->get(route('erp.doctor-visits.photo', $new))->assertOk();

        // A distributor sees only its own visits; field staff cannot open the page.
        $owner = User::create(['name' => 'A Owner', 'email' => 'ao@x.test', 'password' => 'secret-password', 'role' => 'distributor', 'distributor_id' => $this->distA->id]);
        $this->actingAs($owner)->get(route('erp.doctor-visits'))->assertOk()->assertSee('Dr. Mehta')->assertDontSee('Dr. Verma');
        $this->get(route('erp.doctor-visits.show', $other))->assertForbidden();
        $this->actingAs($this->staffA)->get(route('erp.doctor-visits'))->assertForbidden();
    }
}
