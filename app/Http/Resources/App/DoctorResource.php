<?php

namespace App\Http\Resources\App;

class DoctorResource extends ApiResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'qualification' => $this->qualification,
            'phone' => $this->phone, 'email' => $this->email, 'specialization' => $this->specialization,
            'clinic' => $this->clinic, 'area' => $this->area, 'address' => $this->address,
            'last_visited_at' => $this->when(isset($this->last_visited_at), fn () => self::iso($this->last_visited_at)),
        ];
    }
}
