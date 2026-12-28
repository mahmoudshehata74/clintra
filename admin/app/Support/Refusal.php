<?php

namespace App\Support;

final class Refusal
{
    public static function practitionerMessage(array $result): string
    {
        return match ($result['reason'] ?? '') {
            'not_found' => 'العيادة دي مش موجودة',
            'org_disabled' => 'العيادة موقوفة، شغّلها قبل إضافة طبيب',
            'location_mismatch' => 'فرع من الفروع المختارة مش تابع للعيادة',
            'no_owner' => 'مفيش مالك نشط للعيادة',
            'template_missing' => 'إعدادات النظام ناقصة، كلّم الدعم الفني',
            'unchanged' => 'الطبيب ده متسجّل بالفعل',
            'invalid_payload' => 'راجع بيانات الطبيب والفروع وحاول تاني',
            default => self::message($result),
        };
    }

    public static function practitionerStateMessage(array $result): string
    {
        return match ($result['reason'] ?? '') {
            'last_doctor' => 'مينفعش توقف آخر دكتور في العيادة',
            'has_upcoming_visits' => 'الدكتور ده عنده '.($result['count'] ?? 0).' حجز جاي، لازم يتلغوا أو يتنقلوا الأول',
            'org_disabled' => 'العيادة موقوفة، شغّلها الأول',
            'not_found' => 'الدكتور ده مش موجود',
            'unchanged' => 'حالة الدكتور دي متسجّلة بالفعل',
            default => self::message($result),
        };
    }

    public static function supportMessage(array $result): string
    {
        return match ($result['reason'] ?? '') {
            'not_found' => 'الكود ده مش صحيح',
            'unchanged' => 'الكود ده اتستخدم قبل كده',
            'expired' => 'الكود ده خلص، اطلب من المالك كود جديد',
            'org_disabled' => 'حساب العيادة موقوف',
            'no_owner' => 'اللي عمل الكود مبقاش مالك للعيادة',
            'support_active' => 'فيه دعم شغال للعيادة دي دلوقتي',
            default => self::message($result),
        };
    }

    public static function adminMessage(array $result): string
    {
        return match ($result['reason'] ?? '') {
            'email_taken' => 'البريد ده متسجّل لمسؤول أو عليه طلب إضافة مفتوح',
            'expired' => 'طلب إضافة المسؤول انتهى، اطلبه تاني',
            'approval_unavailable' => 'الموافقة مش متاحة دلوقتي، اطلب إضافة المسؤول تاني',
            'unchanged' => 'الطلب ده اتنفّذ قبل كده',
            'not_found' => 'الطلب ده مش موجود',
            'invalid_payload' => 'راجع البريد والاسم وحاول تاني',
            default => self::message($result),
        };
    }

    public static function enrolMessage(array $result): string
    {
        return match ($result['reason'] ?? '') {
            'not_found' => 'الرابط ده مش صحيح، اطلب رابط جديد من المسؤول',
            'expired' => 'الرابط ده خلص، اطلب رابط جديد من المسؤول',
            'unchanged' => 'الرابط ده اتستخدم قبل كده',
            'step_up_failed' => 'كود التحقق مش صح، استخدم الكود اللي ظاهر في التطبيق دلوقتي',
            'invalid_payload' => 'كلمة السر لازم تكون من 12 لحد 72 بايت',
            'rate_limited' => 'محاولات كتير، استنى ربع ساعة',
            default => 'الطلب ماكملش، حاول تاني',
        };
    }

    public static function message(array $result): string
    {
        if ($result['all_sessions_ended'] ?? false) {
            return 'اتقفلت كل جلساتك بعد محاولات غلط كتير، ادخل تاني بعد ربع ساعة';
        }

        return match ($result['reason'] ?? '') {
            'bad_credentials', 'current_password_failed' => 'البيانات دي مش صح',
            'rate_limited' => 'محاولات كتير، استنى ربع ساعة',
            'session_invalid' => 'الجلسة انتهت، سجّل الدخول تاني',
            'password_change_required' => 'لازم تغيّر كلمة السر الأول',
            'step_up_failed' => 'كود التحقق مش صح أو اتستخدم قبل كده',
            'invalid_payload', 'malformed_payload' => 'راجع البيانات وحاول تاني',
            'template_missing' => 'إعدادات النظام ناقصة، كلّم الدعم الفني',
            'not_found' => 'البيانات دي مش موجودة', 'reason_required' => 'اكتب سبب الإيقاف، لحد 200 حرف',
            'unchanged' => 'الحالة دي متسجّلة بالفعل',
            'org_disabled' => 'العيادة موقوفة، شغّلها قبل إصدار الكود',
            'location_mismatch' => 'الفرع ده مش تابع للعيادة',
            'no_owner' => 'مفيش مالك نشط للعيادة',
            'expired' => 'طلب الموافقة انتهى، اطلب كود جديد',
            'same_admin' => 'لازم مسؤول تاني يوافق على الطلب',
            'approval_unavailable' => 'الموافقة مش متاحة، اطلب كود جديد',
            'confirmation_required' => 'قبل الفتح: علّم إن دكتور راجع نتيجة الاختبار والعيادة وافقت كتابةً',
            default => 'الطلب ماكملش، حاول تاني',
        };
    }
}
