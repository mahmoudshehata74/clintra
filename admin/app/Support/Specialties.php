<?php

namespace App\Support;

final class Specialties
{
    public const LABELS = [
        'general' => 'عام',
        'dental' => 'أسنان',
        'physiotherapy' => 'علاج طبيعي',
        'dermatology' => 'جلدية',
        'pediatrics' => 'أطفال',
        'obgyn' => 'نسا وتوليد',
        'ophthalmology' => 'عيون',
        'ent' => 'أنف وأذن وحنجرة',
        'orthopedics' => 'عظام',
        'internal' => 'باطنة',
        'cardiology' => 'قلب',
        'other' => 'أخرى',
    ];

    public static function label(?string $key): string
    {
        return self::LABELS[$key ?? 'general'] ?? self::LABELS['general'];
    }
}
