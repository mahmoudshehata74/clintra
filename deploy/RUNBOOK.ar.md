# دليل تشغيل الخادم الواحد

## الدخول والإعداد الأول

وجّه أسماء `app` و`api` و`admin` إلى عنوان الخادم. أنشئ حاوية B2 خاصة ومفتاح
تطبيق محدود الصلاحيات، وجهّز اسم الحاوية والمنطقة ونقطة S3. بعد دمج عدة النشر
في `main`، افتح Windows PowerShell على جهازك واتصل بعنوان IP للخادم:

```powershell
ssh root@SERVER_IP
```

على الخادم، انسخ المستودع من فرع `main` وجهّز ملف الإعداد:

```sh
git clone --branch main https://github.com/mahmoudshehata74/clintra.git /root/clintra
cd /root/clintra
mkdir -p /etc/clintra
cp deploy/config.example /etc/clintra/clintra.conf
nano /etc/clintra/clintra.conf
bash deploy/bootstrap.sh
```

استبدل `SERVER_IP` بعنوان الخادم الفعلي. في `nano` عدّل النطاقات وبريد
Let's Encrypt ورابط `REPO_URL` إلى رابط المستودع أعلاه وبيانات B2 غير السرية،
ثم احفظ بـ `Ctrl+O` و`Enter` واخرج بـ
`Ctrl+X`. أثناء `bootstrap.sh` أدخل معرّف مفتاح B2 والمفتاح عند الطلب؛ لن
يظهرا على الشاشة. سيطلب كذلك تعيين كلمة مرور `sudo` للمستخدم `clintra`.
احفظ كلمة المرور وعبارة تشفير pgBackRest التي يطبعها مرة واحدة في مدير كلمات
مرور خارج الخادم. احتفظ أيضًا بنسخ أسرار `/etc/clintra/secrets/` المذكورة
في قسم الاستعادة أدناه قبل أي حادث للخادم.

لا تغلق جلسة `root` بعد. افتح نافذة PowerShell ثانية واتصل:

```powershell
ssh clintra@SERVER_IP
```

تحقق من `sudo` في الجلسة الثانية، ثم انشر أول إصدار من `main` فقط، وليس من
فرع ميزة:

```sh
sudo -v
/opt/clintra/deploy/deploy.sh main
sudo /srv/clintra/current/deploy/selftest.sh
```

تأكد من ظهور `PASS` في كل فحوص `selftest.sh` قبل إغلاق جلسة `root`.
إذا فقدت اتصال SSH، افتح لوحة Hetzner ثم الخادم ثم `Console` للوصول إلى
وحدة التحكم، أو استخدم وضع `Rescue` لإصلاح إعداد SSH أو الجدار الناري.

## نشر إصدار والرجوع

للإصدارات التالية شغّل `/srv/clintra/current/deploy/deploy.sh <git-ref>`
بحساب `clintra`. نسخة `/opt/clintra/deploy/` خاصة بالنشر الأول ولا تتحدث
تلقائيًا؛ يطبع `deploy.sh` مسار النسخة التي يعمل منها. بعد النشر
شغّل `sudo /srv/clintra/current/deploy/selftest.sh` وتأكد من ظهور `PASS` في
كل سطر. للرجوع شغّل `deploy.sh --rollback` بحساب `clintra`. الرجوع يغيّر
ملفات التطبيق فقط؛ ترحيلات قاعدة البيانات يجب أن تبقى متوافقة مع الإصدار السابق.

## النسخ والاستعادة

النسخ المشفّرة في حاوية Backblaze B2 تحت `/clintra`. توجد نسخة كاملة يوم
الجمعة 01:00 UTC، ونسخ تفاضلية في بقية الأيام. نفّذ تجربة الاستعادة يدويًا:
`sudo /srv/clintra/current/deploy/restore-rehearsal.sh`. اقرأ النتيجة في
`/var/log/clintra/restore-rehearsal.log`؛ تعمل التجربة تلقائيًا كل شهر.

### استعادة خادم جديد

جهّز خادم Ubuntu 24.04 جديدًا وأسماء DNS وملف الإعداد كما في الخطوات الأولى،
واستخدم نسخة `main` المتوافقة من المستودع. استخرج من مدير كلمات المرور خارج
الخادم كلمات مرور الأدوار `clintra_owner` و`clintra_app` و`clintra_admin_app`،
ومفتاحي `APP_KEY` الأصليين، وعبارة pgBackRest، ومعرّف مفتاح B2 والمفتاح نفسه.
النسخة الفيزيائية تحتوي على أدوار PostgreSQL، لكن ملفات بيئة التطبيق تحتاج
كلمات المرور والمفاتيح الأصلية. شغّل بحساب `root`:

```sh
cd /root/clintra
bash deploy/bootstrap.sh --recover
```

للاستعادة حتى وقت محدد بتوقيت UTC استخدم مثلًا:

```sh
bash deploy/bootstrap.sh --recover --target '2026-12-04T08:00:00Z'
```

تُطلب الأسرار دون إظهارها. يرفض السكربت أي قيمة مفقودة أو مستودع B2 لا يمكن
قراءته، ويفحص وجود النسخة قبل إيقاف PostgreSQL. يحتفظ بنسخة من عنقود الخادم
الجديد الفارغ، ويستعيد العنقود الرئيسي، ثم يشغله ويتحقق منه ويكمل إعداد
PHP-FPM وnginx وTLS والمؤقتات. بعد ذلك افتح جلسة `clintra` ثانية، انشر
`main` وشغّل `sudo /srv/clintra/current/deploy/selftest.sh` وتحقق من كل
النتائج. لا تشغّل bootstrap العادي على خادم جديد مع مستودع B2 قديم؛ سيوجهك
إلى `--recover`.

## عند وجود مشكلة

راجع أسطر `FAIL` في `selftest.sh`، ثم حالة الخدمات عبر `systemctl status`
وسجلاتها عبر `journalctl -u`. افحص مساحة القرص وشهادة HTTPS وآخر نسخة عبر
`sudo -u postgres pgbackrest --stanza=clintra info`. اختبر إعداد nginx باستخدام
`nginx -t` قبل إعادة تحميله. لا تستخدم أوامر مسح قاعدة البيانات على الإنتاج.

احتفظ خارج الخادم في مدير كلمات المرور بعبارة تشفير pgBackRest، ومفتاح B2
ومعرّفه، وكلمات مرور قواعد البيانات لأدوار `clintra_owner` و`clintra_app`
و`clintra_admin_app`، ومفتاحي `APP_KEY` للتطبيق واللوحة، وإمكانية الوصول إلى
مستودع الشفرة وحاوية النسخ.
