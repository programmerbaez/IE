<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Subject extends Model
{
    use HasFactory;

    protected $table = 'subjects';

    protected $guarded = ['id'];

    public function grades(): BelongsToMany
    {
        return $this->belongsToMany(Grade::class)->withPivot('weekly_hours')->withTimestamps();
    }
}
