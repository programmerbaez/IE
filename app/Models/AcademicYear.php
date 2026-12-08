<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
}
