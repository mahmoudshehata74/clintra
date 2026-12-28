<?php

namespace App\Support;

final class ActionLabels
{
    public const ALL = [
        'admin.login' => 'تسجيل دخول',
        'admin.logout' => 'تسجيل خروج',
        'admin.password_change' => 'تغيير كلمة السر',
        'admin.log_view' => 'عرض السجل',
        'figures.view' => 'عرض الأرقام والعيادات',
        'org.provision' => 'إنشاء عيادة',
        'code.mint_request' => 'طلب كود تفعيل',
        'code.mint_approve' => 'الموافقة على كود تفعيل',
        'device.revoke' => 'إلغاء جهاز',
        'practitioner.add' => 'إضافة طبيب',
        'practitioner.deactivate' => 'إيقاف الطبيب',
        'practitioner.activate' => 'تشغيل الطبيب',
        'org.disable' => 'إيقاف العيادة',
        'org.enable' => 'تشغيل العيادة',
        'org.review_settings' => 'إعدادات مساعد الـAI',
        'org.message_settings' => 'إعدادات الرسايل الأوتوماتيك',
        'support.open' => 'دخول دعم',
        'cli.provision' => 'إنشاء عيادة (سطر الأوامر)',
        'cli.mint' => 'كود تفعيل (سطر الأوامر)',
        'cli.revoke' => 'إلغاء جهاز (سطر الأوامر)',
        'cli.admin_create' => 'إضافة مسؤول (سطر الأوامر)',
        'cli.org_disable' => 'إيقاف العيادة (سطر الأوامر)',
        'cli.org_enable' => 'تشغيل العيادة (سطر الأوامر)',
        'admin.create' => 'إضافة مسؤول',
        'admin.create_approve' => 'الموافقة على إضافة مسؤول',
        'admin.enrol' => 'تفعيل حساب مسؤول جديد',
        'cli.admin_totp_reset' => 'كود تحقق جديد لمسؤول (سطر الأوامر)',
        'cli.totp_key_rotate' => 'تغيير مفتاح أكواد التحقق (سطر الأوامر)',
        'cli.totp_seeds_encrypt' => 'تشفير أكواد التحقق (سطر الأوامر)',
    ];

    public static function row(string $action, array $detail): string
    {
        if ($action !== 'figures.view') return self::ALL[$action];
        return match ($detail['operation'] ?? null) {
            'org.detail' => 'عرض العيادة',
            'org.list', 'org.names' => 'عرض أسماء العيادات',
            'admins.view' => 'عرض المسؤولين',
            default => 'عرض الأرقام',
        };
    }
}
