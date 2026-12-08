<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class YearSubject extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    public static function forGroup(Group $group): Builder
    {
        return self::where('academic_year_id', $group->academic_year_id)->where('grade_id', $group->grade_id);
    }
}
