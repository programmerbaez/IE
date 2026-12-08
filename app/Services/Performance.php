<?php

namespace App\Services;

class Performance
{
    public static function label(float $score): string
    {
        return match (true) {
            $score >= 4.6 => 'Superior',
            $score >= 4.0 => 'Alto',
            $score >= 3.0 => 'Básico',
            default => 'Bajo',
        };
    }
}
