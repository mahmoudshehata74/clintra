# دليل تشغيل الخادم الواحد

## الدخول والإعداد الأول

وجّه أسماء `app` و`api` و`admin` إلى الخادم. أنشئ حاوية B2 خاصة ومفتاح تطبيق
محدود الصلاحيات. انسخ `deploy/config.example` إلى
`/etc/clintra/clintra.conf` وعدّل القيم، ثم شغّل `sudo bash deploy/bootstrap.sh`
بحساب `root`. سجّل عبارة تشفير النسخ الاحتياطية التي تظهر مرة واحدة في مدير
كلمات المرور خارج الخادم. افتح جلسة SSH ثانية بحساب `clintra` وتحقق من دخولك
وصلاحية `sudo` قبل إغلاق الجلسة الأولى.

## نشر إصدار والرجوع

شغّل `/opt/clintra/deploy/deploy.sh feat/deploy-kit` بحساب `clintra` للنشر الأول.
للإصدارات التالية استخدم `deploy.sh <git-ref>` من الإصدار الحالي. بعد النشر
شغّل `sudo /srv/clintra/current/deploy/selftest.sh` وتأكد من ظهور `PASS` في
كل سطر. للرجوع شغّل `deploy.sh --rollback` بحساب `clintra`. الرجوع يغيّر
ملفات التطبيق فقط؛ ترحيلات قاعدة البيانات يجب أن تبقى متوافقة مع الإصدار السابق.

## النسخ والاستعادة

النسخ المشفّرة في حاوية Backblaze B2 تحت `/clintra`. توجد نسخة كاملة يوم
الجمعة 01:00 UTC، ونسخ تفاضلية في بقية الأيام. نفّذ تجربة الاستعادة يدويًا:
`sudo /srv/clintra/current/deploy/restore-rehearsal.sh`. اقرأ النتيجة في
`/var/log/clintra/restore-rehearsal.log`؛ تعمل التجربة تلقائيًا كل شهر.

## عند وجود مشكلة

راجع أسطر `FAIL` في `selftest.sh`، ثم حالة الخدمات عبر `systemctl status`
وسجلاتها عبر `journalctl -u`. افحص مساحة القرص وشهادة HTTPS وآخر نسخة عبر
`sudo -u postgres pgbackrest --stanza=clintra info`. اختبر إعداد nginx باستخدام
`nginx -t` قبل إعادة تحميله. لا تستخدم أوامر مسح قاعدة البيانات على الإنتاج.

احتفظ خارج الخادم في مدير كلمات المرور بعبارة تشفير pgBackRest، ومفتاح B2
ومعرّفه، وكلمات مرور قواعد البيانات لأدوار `clintra_owner` و`clintra_app`
و`clintra_admin_app`، ومفتاحي `APP_KEY` للتطبيق واللوحة، وإمكانية الوصول إلى
مستودع الشفرة وحاوية النسخ.
