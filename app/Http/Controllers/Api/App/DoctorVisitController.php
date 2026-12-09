<?php

namespace App\Http\Controllers\Api\App;

use App\Http\Resources\App\DoctorResource;
use App\Http\Resources\App\DoctorVisitResource;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\DoctorVisit;
use App\Models\User;
use App\Services\DoctorVisitService;
use App\Support\Idempotency;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Doctors and doctor visits for the field app. Staff see and record only their own distributor's doctors and their own
 * visits; the Admin Panel (Field team → Doctor Visits) shows everyone's. Visits cannot be edited or deleted from the app.
 */
class DoctorVisitController extends FieldController
{
    public function __construct(private DoctorVisitService $visits) {}

    /** The rules the server enforces on POST /doctor-visits, so the app can follow them before submitting. */
    public function options()
    {
        $c = config('fieldapp.visits');

        return response()->json(['data' => [
            'purposes' => $c['purposes'], 'require_location' => (bool) $c['require_location'], 'max_accuracy_m' => $c['max_accuracy_m'],
            'photo_required' => (bool) $c['photo_required'], 'photo_max_kb' => (int) $c['photo_max_kb'],
            'duplicate_window_minutes' => (int) $c['duplicate_window_minutes'], 'max_backdate_hours' => (int) $c['max_backdate_hours'],
        ]]);
    }

    public function doctors(Request $r)
    {
        $p = $r->validate(['search' => 'nullable|string|max:100', 'area' => 'nullable|string|max:100', 'per_page' => 'nullable|integer|min:1|max:100']);
        $like = fn ($s) => '%'.addcslashes($s, '%_\\').'%';
        $q = Doctor::where('distributor_id', $this->did())->where('status', 'active')
            ->when($p['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', $like($s))
                ->orWhere('phone', 'like', $like($s))->orWhere('clinic', 'like', $like($s))->orWhere('specialization', 'like', $like($s))))
            ->when($p['area'] ?? null, fn ($q, $a) => $q->where('area', $a))
            ->select('doctors.*')->selectSub(DoctorVisit::selectRaw('MAX(visited_at)')->whereColumn('doctor_id', 'doctors.id')->where('user_id', $this->uid()), 'last_visited_at')
            ->orderBy('name');

        return DoctorResource::collection($q->paginate($p['per_page'] ?? 50)->withQueryString());
    }

    /** Add a doctor. One that already exists (same phone, or same name in the same area) is returned with 409, so a retry is safe. */
    public function storeDoctor(Request $r)
    {
        $d = $this->doctorFields($r, '');
        if ($dupe = Doctor::duplicateOf($this->did(), $d['name'], $d['area'] ?? null, $d['phone'] ?? null)) {
            return (new DoctorResource($dupe))->additional(['code' => 'duplicate_doctor',
                'message' => "Dr. {$dupe->name}".($dupe->area ? " in {$dupe->area}" : '').' already exists. Use that record instead of adding it again.'])
                ->response()->setStatusCode(409);
        }
        $doc = Doctor::create($d + ['distributor_id' => $this->did(), 'created_by' => $this->uid()]);
        AuditLog::record('doctor.created', $doc, ['source' => 'field_app']);

        return (new DoctorResource($doc))->response()->setStatusCode(201);
    }

    /** Own visits, newest first. */
    public function index(Request $r)
    {
        $p = $this->listParams($r, ['doctor_id' => 'nullable|integer']);
        $q = DoctorVisit::where('user_id', $this->uid())->where('distributor_id', $this->did())
            ->when($p['doctor_id'] ?? null, fn ($q, $id) => $q->where('doctor_id', $id))
            ->latest('visited_at')->latest('id');

        return DoctorVisitResource::collection($this->applyDateRange($q, $p, 'visited_at')->paginate($p['per_page'] ?? 20)->withQueryString());
    }

    public function show(int $visit)
    {
        return new DoctorVisitResource(DoctorVisit::where('user_id', $this->uid())->where('distributor_id', $this->did())->findOrFail($visit));
    }

    /**
     * Record a visit. JSON, or multipart/form-data when attaching a photo. Requires an Idempotency-Key: a retry returns
     * the original visit (200, Idempotent-Replayed: true). A second visit to the same doctor within the duplicate window
     * returns 409 duplicate_visit with the earlier visit. Without a GPS fix, see fieldapp.visits.require_location.
     */
    public function store(Request $r)
    {
        $key = $this->idempotencyKey($r);
        if ($done = DoctorVisit::where('user_id', $this->uid())->where('idempotency_key', $key)->first()) {
            return $this->created(new DoctorVisitResource($done->load('user')), true);
        }
        $c = config('fieldapp.visits');
        $d = $r->validate([
            'doctor_id' => ['nullable', 'required_without:doctor_name', 'integer', Rule::exists('doctors', 'id')->where('distributor_id', $this->did())->where('status', 'active')],
            'doctor_name' => 'nullable|required_without:doctor_id|string|max:255',
            'purpose' => ['required', Rule::in($c['purposes'])],
            'remarks' => 'nullable|required_if:purpose,Other|string|max:1000',
            'visited_at' => 'nullable|date',
            'latitude' => 'nullable|required_with:longitude|numeric|between:-90,90',
            'longitude' => 'nullable|required_with:latitude|numeric|between:-180,180',
            'accuracy_m' => 'nullable|numeric|min:0|max:100000',
            'location_status' => 'nullable|in:denied,unavailable',
            'address' => 'nullable|string|max:500',
            'photo' => [$c['photo_required'] ? 'required' : 'nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.$c['photo_max_kb']],
        ], [
            'doctor_id.required_without' => 'Choose the doctor you visited, or enter a new doctor’s name.',
            'doctor_id.exists' => 'This doctor is not in your list. Refresh the doctor list and choose again.',
            'purpose.in' => 'Choose a visit purpose: '.implode(', ', $c['purposes']).'.',
            'remarks.required_if' => 'Write what the visit was about.',
            'photo.required' => 'Take a photo at the doctor’s place to record the visit.',
        ]);

        // Location: a real fix, or a clear reason why there is none.
        $hasFix = isset($d['latitude'], $d['longitude']);
        if ($hasFix && (float) $d['latitude'] === 0.0 && (float) $d['longitude'] === 0.0) {
            $hasFix = false; // 0,0 is the classic "no fix" placeholder from devices, not a real location
            $d['location_status'] ??= 'unavailable';
        }
        if (! $hasFix && $c['require_location']) {
            return response()->json(['code' => 'location_required', 'message' => ($d['location_status'] ?? null) === 'denied'
                ? 'Location permission is off. Allow the app to use your location (Settings → Apps → SL Pharma → Location), then submit the visit again.'
                : 'Your location could not be found. Turn on GPS / location, wait a few seconds outdoors or near a window, then submit the visit again.',
                'errors' => ['latitude' => ['A GPS location is required to record a doctor visit.']]], 422);
        }
        if ($hasFix && $c['max_accuracy_m'] !== null && isset($d['accuracy_m']) && (float) $d['accuracy_m'] > $c['max_accuracy_m']) {
            return response()->json(['code' => 'location_inaccurate',
                'message' => 'Your location is only accurate to about '.round($d['accuracy_m']).' m (needs '.$c['max_accuracy_m'].' m or better). Wait a few seconds for a better GPS fix and try again.',
                'errors' => ['accuracy_m' => ['Location is not accurate enough.']]], 422);
        }

        // Visit time: device time if it is plausible (allows offline capture), otherwise now.
        $now = CarbonImmutable::now();
        $client = isset($d['visited_at']) ? CarbonImmutable::parse($d['visited_at']) : null;
        if ($client && ($client->gt($now->addMinutes(5)) || $client->lt($now->subHours($c['max_backdate_hours'])))) {
            throw ValidationException::withMessages(['visited_at' => 'The visit time is not valid. Check the phone’s date and time; visits can be sent up to '.$c['max_backdate_hours'].' hours later.']);
        }

        $doctor = isset($d['doctor_id']) ? Doctor::findOrFail($d['doctor_id']) : $this->findOrCreateDoctor($r);
        $dupe = null;
        [$visit, $replayed] = Idempotency::run(DoctorVisit::class, 'user_id', $this->uid(), $key, function () use ($r, $doctor, $d, $hasFix, $client, $now, $key, &$dupe) {
            [$v, $dupe] = $this->visits->record($r->user(), $doctor, [
                'purpose' => $d['purpose'], 'remarks' => $d['remarks'] ?? null,
                'visited_at' => ($client ?? $now)->setTimezone(config('app.timezone')), 'client_visited_at' => $client?->setTimezone(config('app.timezone')),
                'latitude' => $hasFix ? round((float) $d['latitude'], 7) : null, 'longitude' => $hasFix ? round((float) $d['longitude'], 7) : null,
                'accuracy_m' => $hasFix && isset($d['accuracy_m']) ? round((float) $d['accuracy_m'], 2) : null,
                'location_status' => $hasFix ? 'captured' : ($d['location_status'] ?? 'unavailable'),
                'address' => $d['address'] ?? null, 'idempotency_key' => $key,
            ], $r->file('photo'));

            return $v;
        });
        if ($dupe) {
            return (new DoctorVisitResource($dupe->load('user')))->additional(['code' => 'duplicate_visit',
                'message' => "You already recorded a visit to Dr. {$dupe->doctor_name} at ".$dupe->visited_at->setTimezone(config('fieldapp.timezone'))->format('h:i A').'. It was not saved twice.'])
                ->response()->setStatusCode(409);
        }

        return $this->created(new DoctorVisitResource($visit->load('user')), $replayed);
    }

    /** A new doctor typed on the visit form: reuse the existing record if it is the same doctor. */
    private function findOrCreateDoctor(Request $r): Doctor
    {
        $d = $this->doctorFields($r, 'doctor_');
        if ($dupe = Doctor::duplicateOf($this->did(), $d['name'], $d['area'] ?? null, $d['phone'] ?? null)) {
            return $dupe;
        }
        $doc = Doctor::create($d + ['distributor_id' => $this->did(), 'created_by' => $this->uid()]);
        AuditLog::record('doctor.created', $doc, ['source' => 'field_app_visit']);

        return $doc;
    }

    /** Validated doctor details; $prefix '' for POST /doctors, 'doctor_' on the visit form. */
    private function doctorFields(Request $r, string $prefix): array
    {
        $v = $r->validate([
            $prefix.'name' => 'required|string|max:255', $prefix.'phone' => 'nullable|string|max:20',
            $prefix.'specialization' => 'nullable|string|max:100', $prefix.'clinic' => 'nullable|string|max:255',
            $prefix.'area' => 'nullable|string|max:100', $prefix.'address' => 'nullable|string|max:500',
        ], [$prefix.'name.required' => 'Enter the doctor’s name.']);
        $d = [];
        foreach (['name', 'phone', 'specialization', 'clinic', 'area', 'address'] as $f) {
            $val = isset($v[$prefix.$f]) ? trim(preg_replace('/\s+/', ' ', $v[$prefix.$f])) : null;
            if ($val !== null && $val !== '') {
                $d[$f] = $val;
            }
        }
        $d['name'] = preg_replace('/^dr\.?\s+/i', '', $d['name']) ?: $d['name'];
        if (isset($d['phone'])) {
            $d['phone'] = User::normalizePhone($d['phone']) ?? throw ValidationException::withMessages([$prefix.'phone' => 'Enter a valid 10-digit mobile number.']);
        }

        return $d;
    }
}
