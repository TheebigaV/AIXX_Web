<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** A university, training centre or professional body that lists courses on AIXX. */
class Institution extends Model
{
    protected $guarded = ['id', 'status', 'status_note', 'approved_at'];

    protected $casts = ['approved_at' => 'datetime'];

    public function users()
    {
        return $this->hasMany(InstitutionUser::class);
    }

    public function courses()
    {
        return $this->hasMany(InstitutionCourse::class);
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function present(bool $full = false): array
    {
        $base = [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'type' => $this->type,
            'city' => $this->city,
            'logo_url' => $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null,
        ];

        return $full ? $base + [
            'description' => $this->description,
            'website' => $this->website,
            'email' => $this->email,
            'phone' => $this->phone,
            'address' => $this->address,
            'registration_number' => $this->registration_number,
            'status' => $this->status,
        ] : $base;
    }
}
