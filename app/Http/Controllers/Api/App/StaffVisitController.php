<?php

namespace App\Http\Controllers\Api\App;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\DoctorVisit;
use App\Services\DoctorVisitService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * POST /api/app/staff-visits — simplified visit submission.
 * The caller supplies full doctor details inline; the server upserts the doctor record
 * and writes a DoctorVisit so the visit appears in the Admin Panel under Doctor Visits.
 */
class StaffVisitController extends FieldController
{
    public function __construct(private DoctorVisitService $visits) {}

    public function store(Request $r)
    {
        $d = $r->validate([
            'doctor_name'      => 'required|string|max:255',
            'qualification'    => 'nullable|string|max:100',
            'specialization'   => 'nullable|string|max:100',
            'clinic_name'      => 'nullable|string|max:255',
            'mobile'           => 'nullable|string|max:20',
            'email'            => 'nullable|email|max:255',
            'area'             => 'nullable|string|max:100',
            'address'          => 'nullable|string|max:500',
            'remarks'          => 'nullable|string|max:1000',
            'latitude'         => 'nullable|required_with:longitude|numeric|between:-90,90',
            'longitude'        => 'nullable|required_with:latitude|numeric|between:-180,180',
            'accuracy_m'       => 'nullable|numeric|min:0|max:100000',
            'client_timestamp' => 'nullable|date',
        ]);

        // Normalise phone
        $phone = null;
        if (! empty($d['mobile'])) {
            $phone = \App\Models\User::normalizePhone($d['mobile'])
                ?? throw ValidationException::withMessages(['mobile' => 'Enter a valid 10-digit mobile number.']);
        }

        // Upsert doctor (reuse if same phone or same name+area under this distributor)
        $doctorName = preg_replace('/^dr\.?\s+/i', '', trim($d['doctor_name'])) ?: trim($d['doctor_name']);
        $doctor = Doctor::duplicateOf($this->did(), $doctorName, $d['area'] ?? null, $phone)
            ?? Doctor::create([
                'distributor_id' => $this->did(),
                'name'           => $doctorName,
                'qualification'  => $d['qualification'] ?? null,
                'specialization' => $d['specialization'] ?? null,
                'clinic'         => $d['clinic_name'] ?? null,
                'phone'          => $phone,
                'email'          => $d['email'] ?? null,
                'area'           => $d['area'] ?? null,
                'address'        => $d['address'] ?? null,
                'created_by'     => $this->uid(),
            ]);

        // Update any new fields on an existing doctor record
        $doctor->fill(array_filter([
            'qualification' => $d['qualification'] ?? null,
            'specialization' => $d['specialization'] ?? null,
            'clinic'        => $d['clinic_name'] ?? null,
            'email'         => $d['email'] ?? null,
        ], fn ($v) => $v !== null))->save();

        $hasFix = isset($d['latitude'], $d['longitude'])
            && ! ((float) $d['latitude'] === 0.0 && (float) $d['longitude'] === 0.0);

        $now    = CarbonImmutable::now();
        $client = ! empty($d['client_timestamp']) ? CarbonImmutable::parse($d['client_timestamp']) : null;
        $visitedAt = ($client && $client->lte($now->addMinutes(5)) && $client->gte($now->subHours(48)))
            ? $client->setTimezone(config('app.timezone'))
            : $now;

        [$visit, $dupe] = $this->visits->record($r->user(), $doctor, [
            'purpose'          => 'Product detailing',
            'remarks'          => $d['remarks'] ?? null,
            'visited_at'       => $visitedAt,
            'client_visited_at' => $client?->setTimezone(config('app.timezone')),
            'latitude'         => $hasFix ? round((float) $d['latitude'], 7) : null,
            'longitude'        => $hasFix ? round((float) $d['longitude'], 7) : null,
            'accuracy_m'       => $hasFix && isset($d['accuracy_m']) ? round((float) $d['accuracy_m'], 2) : null,
            'location_status'  => $hasFix ? 'captured' : 'unavailable',
            'address'          => $d['address'] ?? null,
            'idempotency_key'  => $this->idempotencyKey($r),
        ]);

        if ($dupe) {
            return response()->json([
                'code'    => 'duplicate_visit',
                'message' => "Visit to Dr. {$dupe->doctor_name} already recorded at "
                    . $dupe->visited_at->setTimezone(config('fieldapp.timezone'))->format('h:i A')
                    . '. Not saved twice.',
                'data'    => ['id' => $dupe->id],
            ], 409);
        }

        AuditLog::record('staff_visit.recorded', $visit, ['doctor' => $doctor->name]);

        return response()->json([
            'message' => 'Visit recorded successfully.',
            'data'    => [
                'id'         => $visit->id,
                'doctor_id'  => $doctor->id,
                'doctor'     => 'Dr. '.$doctor->name,
                'visited_at' => $visit->visited_at->toIso8601String(),
                'location'   => $hasFix
                    ? ['latitude' => $visit->latitude, 'longitude' => $visit->longitude, 'accuracy_m' => $visit->accuracy_m]
                    : null,
            ],
        ], 201);
    }
}
