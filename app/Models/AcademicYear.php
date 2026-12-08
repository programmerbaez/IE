<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class AcademicYear extends Model
{
    use HasFactory;

    protected $table = 'academic_years';

    protected $guarded = ['id'];

    public function periods(): HasMany
    {
        return $this->hasMany(Period::class);
    }

    public function groups(): HasMany
    {
        return $this->hasMany(Group::class);
    }

    public function allowsEditing(): bool
    {
        return $this->finalized_at === null && (bool) $this->editing_enabled;
    }

    public function curriculum(): HasMany
    {
        return $this->hasMany(YearSubject::class);
    }

    public function assessmentPolicy(): ?array
    {
        $settings = DB::table('annual_policies')->where('academic_year_id', $this->id)->value('settings');

        return $settings === null ? null : json_decode($settings, true, flags: JSON_THROW_ON_ERROR);
    }
}
