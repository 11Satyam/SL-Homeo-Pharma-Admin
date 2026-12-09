<?php

namespace App\Http\Resources\App;

/** Locations are labelled device_reported: the server cannot verify GPS. */
class DoctorVisitResource extends ApiResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'doctor' => ['id' => $this->doctor_id, 'name' => $this->doctor_name, 'phone' => $this->doctor_phone],
            'staff' => ['id' => $this->user_id, 'name' => $this->whenLoaded('user', fn () => $this->user->name)],
            'purpose' => $this->purpose, 'remarks' => $this->remarks,
            'visited_at' => self::iso($this->visited_at), 'client_visited_at' => self::iso($this->client_visited_at),
            'recorded_at' => self::iso($this->created_at),
            'location' => [
                'status' => $this->location_status,
                'latitude' => $this->latitude, 'longitude' => $this->longitude, 'accuracy_m' => $this->accuracy_m,
                'source' => $this->latitude !== null ? 'device_reported' : null,
                'address' => $this->address, // device-sent, or looked up from the coordinates just after saving (then null in the first reply)
            ],
            'has_photo' => (bool) $this->photo_path,
        ];
    }
}
