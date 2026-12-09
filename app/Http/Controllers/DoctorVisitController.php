<?php

namespace App\Http\Controllers;

use App\Models\Doctor;
use App\Models\DoctorVisit;
use App\Models\User;
use App\Support\BusinessDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Admin Panel → Field team → Doctor Visits. Read-only: visits come only from the field app (POST /api/app/doctor-visits).
 * Admin and viewers see every distributor; a distributor or its accounts manager sees only its own.
 */
class DoctorVisitController extends Controller
{
    private function did(): ?int
    {
        return auth()->user()->scopedDistributorId();
    }

    private function scoped($q, string $col = 'distributor_id')
    {
        return $this->did() ? $q->where($col, $this->did()) : $q;
    }

    public function index(Request $r)
    {
        $f = $r->validate([
            'tab' => 'nullable|in:visits,doctors,staff', 'date' => 'nullable|date_format:Y-m-d',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'user_id' => 'nullable|integer', 'doctor_id' => 'nullable|integer', 'q' => 'nullable|string|max:100',
            'gps' => 'nullable|in:captured,missing',
        ], ['to.after_or_equal' => 'The "to" date must be on or after the "from" date.']);
        if (! empty($f['date'])) {
            $f['from'] = $f['to'] = $f['date'];
        }
        $tab = $f['tab'] ?? 'visits';

        // Visits matching every filter except tab (dates are business days in IST).
        $visits = fn () => $this->scoped(DoctorVisit::query())
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('visited_at', '>=', BusinessDay::range($d)[0]))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('visited_at', '<=', BusinessDay::range($d)[1]))
            ->when($f['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['doctor_id'] ?? null, fn ($q, $v) => $q->where('doctor_id', $v))
            ->when($f['gps'] ?? null, fn ($q, $g) => $g === 'captured' ? $q->whereNotNull('latitude') : $q->whereNull('latitude'))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('doctor_name', 'like', '%'.addcslashes($s, '%_\\').'%')
                ->orWhere('purpose', 'like', '%'.addcslashes($s, '%_\\').'%')->orWhere('remarks', 'like', '%'.addcslashes($s, '%_\\').'%')));

        $data = [
            'tab' => $tab, 'f' => $f,
            'stats' => [
                'visits' => $visits()->count(), 'doctors' => $visits()->distinct()->count('doctor_id'),
                'staff' => $visits()->distinct()->count('user_id'), 'noGps' => $visits()->whereNull('latitude')->count(),
                'today' => $this->scoped(DoctorVisit::where('visited_at', '>=', BusinessDay::range()[0]))->count(),
            ],
            'staffList' => $this->scoped(User::where('role', 'staff'))->orderBy('name')->get(['id', 'name']),
            'doctorList' => $this->scoped(Doctor::query())->orderBy('name')->get(['id', 'name', 'area']),
            'doctor' => ! empty($f['doctor_id']) ? $this->scoped(Doctor::with('distributor'))->find($f['doctor_id']) : null,
            'person' => ! empty($f['user_id']) ? $this->scoped(User::with('distributor'))->find($f['user_id']) : null,
        ];

        if ($tab === 'doctors') {
            $agg = $visits()->groupBy('doctor_id')->selectRaw('doctor_id, COUNT(*) as n, MAX(visited_at) as last_at, COUNT(DISTINCT user_id) as reps')->get()->keyBy('doctor_id');
            $data['rows'] = $this->scoped(Doctor::with('distributor'))->whereIn('id', $agg->keys())->orderBy('name')->paginate(50)->withQueryString()
                ->through(fn ($d) => tap($d, fn ($d) => [$d->visits_n, $d->last_at, $d->reps] = [(int) $agg[$d->id]->n, $agg[$d->id]->last_at, (int) $agg[$d->id]->reps]));
        } elseif ($tab === 'staff') {
            $agg = $visits()->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n, MAX(visited_at) as last_at, COUNT(DISTINCT doctor_id) as docs, SUM(CASE WHEN latitude IS NULL THEN 1 ELSE 0 END) as no_gps')->get()->keyBy('user_id');
            $data['rows'] = User::with('distributor')->whereIn('id', $agg->keys())->orderBy('name')->paginate(50)->withQueryString()
                ->through(fn ($u) => tap($u, fn ($u) => [$u->visits_n, $u->last_at, $u->docs, $u->no_gps] = [(int) $agg[$u->id]->n, $agg[$u->id]->last_at, (int) $agg[$u->id]->docs, (int) $agg[$u->id]->no_gps]));
        } else {
            $data['rows'] = $visits()->with('user', 'doctor', 'distributor')->latest('visited_at')->latest('id')->paginate(50)->withQueryString();
            // Map: the most recent 500 matching visits that have coordinates.
            $data['points'] = $visits()->with('user:id,name')->whereNotNull('latitude')->latest('visited_at')->limit(500)
                ->get(['id', 'user_id', 'doctor_name', 'purpose', 'visited_at', 'latitude', 'longitude', 'accuracy_m', 'address'])
                ->map(fn ($v) => ['id' => $v->id, 'lat' => $v->latitude, 'lng' => $v->longitude, 'acc' => $v->accuracy_m, 'doctor' => $v->doctor_name,
                    'staff' => $v->user?->name, 'purpose' => $v->purpose, 'address' => $v->address,
                    'at' => $v->visited_at->setTimezone('Asia/Kolkata')->format('d M Y h:i A'), 'url' => route('erp.doctor-visits.show', $v->id)])->values();
        }

        return view('erp.doctor-visits', $data);
    }

    public function show(DoctorVisit $visit)
    {
        abort_if($this->did() && $this->did() !== $visit->distributor_id, 403);
        $visit->load('user', 'doctor', 'distributor');

        return view('erp.doctor-visit', ['v' => $visit,
            'recent' => DoctorVisit::with('user')->where('doctor_id', $visit->doctor_id)->where('id', '!=', $visit->id)->latest('visited_at')->limit(10)->get()]);
    }

    public function photo(DoctorVisit $visit)
    {
        abort_if($this->did() && $this->did() !== $visit->distributor_id, 403);
        $disk = Storage::disk(config('fieldapp.visits.photo_disk'));
        abort_unless($visit->photo_path && $disk->exists($visit->photo_path), 404);

        return $disk->response($visit->photo_path, 'visit-'.$visit->id.'.'.pathinfo($visit->photo_path, PATHINFO_EXTENSION),
            ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }
}
