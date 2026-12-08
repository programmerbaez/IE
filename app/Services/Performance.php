<?php

namespace App\Services;

class Performance
{
    public static function label(float $score, ?array $scale = null): string
    {
        return match (true) {
            $score >= ($scale['superior'] ?? 4.6) => 'Superior',
            $score >= ($scale['high'] ?? 4.0) => 'Alto',
            $score >= ($scale['basic'] ?? 3.0) => 'Básico',
            default => 'Bajo',
        };
    }
}
