<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\DoctorVisit;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use function Illuminate\Support\defer;

/**
 * Records a doctor visit from the field app. The doctor row is locked while the visit is written, so two
 * submissions for the same doctor cannot both slip past the duplicate-window check.
 */
class DoctorVisitService
{
    /**
     * @param  array{purpose:string, remarks?:?string, visited_at:\DateTimeInterface, client_visited_at?:?\DateTimeInterface,
     *   latitude?:?float, longitude?:?float, accuracy_m?:?float, location_status:string, address?:?string, idempotency_key:string}  $d
     * @return array{0: DoctorVisit, 1: ?DoctorVisit} [visit, duplicate] — when duplicate is set nothing was saved
     */
    public function record(User $u, Doctor $doctor, array $d, ?UploadedFile $photo = null): array
    {
        $disk = config('fieldapp.visits.photo_disk');
        $path = $photo?->store('doctor-visits/'.$u->distributor_id, $disk);

        try {
            $out = DB::transaction(function () use ($u, $doctor, $d, $path) {
                $doc = Doctor::lockForUpdate()->findOrFail($doctor->id);
                $window = (int) config('fieldapp.visits.duplicate_window_minutes');
                if ($window > 0 && ($dupe = DoctorVisit::where('user_id', $u->id)->where('doctor_id', $doc->id)
                    ->where('created_at', '>=', now()->subMinutes($window))->latest('id')->first())) {
                    return [$dupe, $dupe];
                }
                $v = DoctorVisit::create([
                    'distributor_id' => $u->distributor_id, 'user_id' => $u->id, 'doctor_id' => $doc->id,
                    'doctor_name' => $doc->name, 'doctor_phone' => $doc->phone,
                    'purpose' => $d['purpose'], 'remarks' => $d['remarks'] ?? null,
                    'visited_at' => $d['visited_at'], 'client_visited_at' => $d['client_visited_at'] ?? null,
                    'latitude' => $d['latitude'] ?? null, 'longitude' => $d['longitude'] ?? null, 'accuracy_m' => $d['accuracy_m'] ?? null,
                    'location_status' => $d['location_status'],
                    'address' => ($d['address'] ?? null) ?: null, 'address_source' => ($d['address'] ?? null) ? 'device' : null,
                    'photo_path' => $path, 'idempotency_key' => $d['idempotency_key'],
                ]);
                AuditLog::record('doctor_visit.recorded', $v, ['doctor' => $doc->name, 'location' => $v->location_status, 'accuracy_m' => $v->accuracy_m]);

                return [$v, null];
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk($disk)->delete($path);
            }
            throw $e;
        }
        if ($out[1] && $path) {
            Storage::disk($disk)->delete($path); // duplicate: nothing was saved, so drop the uploaded photo
        }
        if (! $out[1]) {
            $this->lookUpAddress($out[0]);
        }

        return $out;
    }

    /** Place name from the coordinates, after the response is sent (same free map service as attendance). */
    public function lookUpAddress(DoctorVisit $v): void
    {
        $geo = app(Geocoder::class);
        if ($geo->enabled() && $v->hasLocation() && ! $v->address) {
            defer(function () use ($geo, $v) {
                if ($label = $geo->reverse($v->latitude, $v->longitude)) {
                    $v->forceFill(['address' => $label, 'address_source' => 'map'])->saveQuietly();
                }
            });
        }
    }
}
