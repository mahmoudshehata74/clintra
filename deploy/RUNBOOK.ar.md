# دليل تشغيل الخادم الواحد

## Oracle Cloud

اختر المنطقة الرئيسية للحساب بعناية؛ لا يمكن تغييرها لاحقًا، والموارد المجانية
متاحة فيها فقط. منطقة `eu-frankfurt-1` في ألمانيا خيار داخل الاتحاد الأوروبي.
أنشئ خادمًا بشكل `VM.Standard.A1.Flex` بإجمالي 2 OCPU و12 GB من الذاكرة،
وحجم إقلاع 100 GB. هذه الموارد ضمن الحد المجاني الحالي، بما فيه حد 200 GB
المشترك لأحجام التخزين؛ تُحاسب الزيادة عن الحد المجاني في حساب PAYG.
اختر صورة Canonical Ubuntu 24.04 بمعمارية aarch64. أضف قاعدتي دخول
TCP 80 وTCP 443 إلى VCN Security List، مع إبقاء TCP 22 مفتوحًا.

اتصل أولًا بـ `ssh ubuntu@SERVER_IP` ثم شغّل `sudo -i`، وبعدها اتبع خطوات
الإعداد المعتادة أدناه. يأخذ bootstrap مفاتيح مستخدم `ubuntu` عند تشغيله
عبر sudo، ويزيل خيارات الأمر الإجباري، ويتحقق من مفاتيح `clintra` وإعدادات
SSH قبل تعطيل دخول الجذر وكلمات المرور. ينقل قواعد iptables الدائمة إلى
نسخ احتياطية مؤرخة ويجعل UFW مدير الجدار الناري الوحيد، مع إبقاء منفذ SSH
مفتوحًا. يحفظ قواعد `OUTPUT` و`InstanceServices` التي تحمي خدمات Oracle
في ملفات UFW الدائمة `before.rules` و`before6.rules` عند الحاجة، ويتحقق من
تفعيلها بعد إعادة تحميل الجدار. تنتقل قواعد `OUTPUT` إلى سلسلة
`ufw-before-output` حتى لا تتكرر عند كل إعادة تحميل. اترك الجلسة الأولى مفتوحة حتى تنجح جلسة
`clintra` الثانية.

عند فقدان الخادم بالكامل، قد تضيع نحو دقيقة من أحدث البيانات إذا كانت أرشفة
WAL تعمل بصورة سليمة. Hetzner هو هدف الاستعادة؛ استخدم عليه
`bootstrap.sh --recover`.

[الموارد المجانية](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm)،
[المنطقة الرئيسية](https://docs.oracle.com/en-us/iaas/Content/Identity/regions/managingregions.htm)،
[مناطق الاتحاد الأوروبي](https://docs.oracle.com/en-us/iaas/Content/General/Concepts/regions.htm)،
[صور Ubuntu](https://docs.oracle.com/en-us/iaas/images/ubuntu-2404/index.htm)،
[قواعد VCN](https://docs.oracle.com/en-us/iaas/Content/Security/Reference/configuration_tasks.htm).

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

## تجهيز عيادة جديدة

أنشئ العيادة من لوحة الإدارة (**عيادة جديدة**) أو بالأمر
`php artisan clintra:provision`، وسلّم كود التفعيل لصاحب العيادة نفسه فقط. تبدأ
العيادة والحسابات مفعّلة، فلا بد أن يكون صاحب العيادة حاضرًا عند تجهيز أول جهاز:
يُدخل رقم هاتفه وكود التفعيل، ثم يختار على شاشة «إنشاء حسابك» اسم مستخدم وكلمة
مرور ورقمًا سريًا من 4 أرقام. تُظهر الشاشة اسم المستخدم مرة أخرى؛ يحتفظ به صاحب
العيادة مع كلمة المرور.

كل جهاز بعد ذلك يحتاج كودًا جديدًا:

```sh
php artisan clintra:mint-activation-code ORG_ID LOCATION_ID
```

وعليه يسجّل صاحب العيادة الدخول باسم المستخدم وكلمة المرور. قبل أن ينشئ أول
جهاز الحساب، يعرض أي جهاز آخر أن صاحب العيادة ما زال يجهّز حسابه من أول جهاز.

إذا ضاع أول جهاز أو مُسحت بياناته قبل إنشاء الحساب، سجّل جهازًا بديلًا بكود جهاز
جديد كما سبق، ثم أصدر كود استرداد صالحًا 24 ساعة. ويصلح الكود نفسه إذا نسي صاحب
العيادة كلمة المرور:

```sh
php artisan clintra:mint-activation-code ORG_ID LOCATION_ID --purpose=owner-recovery
```

ويستخدمه صاحب العيادة في «استرداد حساب مالك العيادة» على جهاز آخر مسجّل.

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

أطفئ الخادم القديم أولًا. جهّز خادم Ubuntu 24.04 جديدًا وأسماء DNS وملف الإعداد كما في الخطوات الأولى،
واستخدم نسخة `main` المتوافقة من المستودع. استخرج من مدير كلمات المرور خارج
الخادم كلمات مرور الأدوار `clintra_owner` و`clintra_app` و`clintra_admin_app` و`clintra_worker`،
ومفتاحي `APP_KEY` الأصليين، ومفتاح `PANEL_TOTP_KEY`، وعبارة pgBackRest، ومعرّف مفتاح B2 والمفتاح نفسه.
السكربت بيتأكد إن `PANEL_TOTP_KEY` بيفك تشفير أكواد التحقق المستعادة لكل المسؤولين، ويوقف لو لأ.
النسخة الفيزيائية تحتوي على أدوار PostgreSQL، لكن ملفات بيئة التطبيق تحتاج
كلمات المرور والمفاتيح الأصلية. شغّل بحساب `root`:

```sh
cd /root/clintra
bash deploy/bootstrap.sh --recover
```

قبل إيقاف PostgreSQL والاستعادة، اكتب العبارة التالية حرفيًا عند الطلب:
`the old server is powered off`. يرفض السكربت أي نص آخر.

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

### تجربة الاستعادة والإنتاج ما زال يعمل

1. أنشئ خادم Ubuntu 24.04 مؤقتًا منفصلًا. اترك DNS موجّهًا إلى خادم الإنتاج.
   أنشئ مفتاح تطبيق B2 **منفصلًا للقراءة فقط** ومقيّدًا بحاوية النسخ، ولا
   تستخدم مفتاح الإنتاج القادر على الكتابة.
2. انسخ نسخة `main` المتوافقة على الخادم المؤقت. نفّذ أوامر `mkdir -p
   /etc/clintra` و`cp deploy/config.example /etc/clintra/clintra.conf`،
   ثم عدّل الملف باستخدام `nano` بالقيم الصحيحة. جهّز كلمات مرور قاعدة
   البيانات الأصلية ومفتاحي `APP_KEY` ومفتاح `PANEL_TOTP_KEY` وعبارة pgBackRest من مدير كلمات المرور.
   شغّل بحساب `root`:

   ```sh
   cd /root/clintra
   bash deploy/bootstrap.sh --recover --drill
   ```

   أدخل معرّف مفتاح B2 المنفصل للقراءة فقط والمفتاح عند الطلب. لا تحتاج
   إلى إطفاء خادم الإنتاج للتجربة.
3. يعيد السكربت البيانات مع `archive_mode=off` ويتحقق منه، ويستخدم شهادات
   TLS ذاتية التوقيع. لا يثبت أو يفعّل مؤقتات النسخ أو المجدول، ولا يشغّل
   Certbot. يحفظ علامة `/etc/clintra/.drill` لكي يتجاوز `deploy.sh` أوامر
   النسخ ويختبر HTTPS محليًا فقط.
4. افتح جلسة ثانية بحساب `clintra`، ثم شغّل:

   ```sh
   /opt/clintra/deploy/deploy.sh main
   sudo /srv/clintra/current/deploy/selftest.sh
   for table in organizations patients visits payments; do
       sudo -u postgres psql -XAt -d clintra -c "SELECT '$table', count(*) FROM $table"
   done
   ```

   يجب أن يظهر `DRILL server — backups disabled` وأن تنجح فحوص المؤقتات
   المعطّلة و`archive_mode off`. قارن أعداد الصفوف بأعداد الإنتاج المسجلة
   وقت النسخة؛ قد تختلف عن الإنتاج الحي لأن البيانات تغيرت بعد النسخ.
5. سجّل نتيجة التجربة، ثم احذف الخادم المؤقت بعد الفحص. لا توجّه DNS
   الخاص بالإنتاج إلى خادم التجربة.

## عند وجود مشكلة

راجع أسطر `FAIL` في `selftest.sh`، ثم حالة الخدمات عبر `systemctl status`
وسجلاتها عبر `journalctl -u`. افحص مساحة القرص وشهادة HTTPS وآخر نسخة عبر
`sudo -u postgres pgbackrest --stanza=clintra info`. اختبر إعداد nginx باستخدام
`nginx -t` قبل إعادة تحميله. لا تستخدم أوامر مسح قاعدة البيانات على الإنتاج.

احتفظ خارج الخادم في مدير كلمات المرور بعبارة تشفير pgBackRest، ومفتاح B2
ومعرّفه، وكلمات مرور قواعد البيانات لأدوار `clintra_owner` و`clintra_app`
و`clintra_admin_app` و`clintra_worker`، ومفتاحي `APP_KEY` للتطبيق واللوحة، ومفتاح `PANEL_TOTP_KEY`
(بيشفّر أكواد التحقق بتاعة المسؤولين؛ من غيره محدش من المسؤولين يقدر يدخل)، وإمكانية الوصول إلى
مستودع الشفرة وحاوية النسخ.

### مسؤولين اللوحة ومفتاح `PANEL_TOTP_KEY`

- إضافة مسؤول بتتم من اللوحة (صفحة «المسؤولين») بكود تحقق جديد. لو فيه مسؤولين اتنين أو أكتر،
  الطلب محتاج موافقة مسؤول تاني. اللي بيكمّل الإضافة بيشوف رابط تفعيل مرة واحدة؛ ابعته للمسؤول
  الجديد بنفسك. الرابط بيشتغل مرة واحدة خلال 24 ساعة، والمسؤول الجديد هو اللي بيختار كلمة السر
  ويفعّل كود التحقق.
- لو `ADMIN_IP_ALLOWLIST` متظبط، المسؤول الجديد لازم يفتح الرابط من عنوان مسموح بيه.
- كل إضافة بتظهر في الصفحة الرئيسية للوحة 7 أيام. لو إضافة مش متوقعة: راجع سجل الإدارة فوراً.
- أول مسؤول، أو لو كل المسؤولين اتقفلوا برّه: على السيرفر بحساب `clintra` وبيئة سطر أوامر الـAPI،
  `php artisan clintra:admin:create {email} {name}`. ولمسؤول ضاع منه تطبيق التحقق:
  `php artisan clintra:admin:reset-totp {email}`. الاتنين بيطلبوا `PANEL_TOTP_KEY` من غير ما يظهر.
- خادم اتعمله bootstrap قبل التحديث ده: مرة واحدة بحساب `root`
  `bash deploy/panel-totp-key.sh install`، احفظ المفتاح اللي بيظهر في مدير كلمات المرور، وبعدين انشر.
  متعملش `--rollback` لإصدار أقدم من كده.
- خادم اتعمله bootstrap قبل المرحلة 2 و4: `deploy.sh` هيرفض لحد ما أدوار قاعدة البيانات الجديدة تتعمل.
  مرة واحدة بحساب `root`، من نسخة من المستودع فيها الإصدار الجديد (`git pull` في `/srv/clintra/source` مثلاً)،
  شغّل `bash deploy/feature-roles.sh install`. هيعمل كلمة سر `clintra_worker` والأدوار الأربعة، ويطبع كلمة السر
  مرة واحدة: احفظها في مدير كلمات المرور مع باقي كلمات مرور قاعدة البيانات، وبعدين انشر.
- تغيير المفتاح: `bash deploy/panel-totp-key.sh rotate` بحساب `root`، واحفظ المفتاح الجديد بدل القديم.
  لو السكربت وقف في النص، المفتاح الجديد محفوظ في `/etc/clintra/secrets/panel-totp-key.pending`؛ متمسحوش قبل ما تتأكد إن اللوحة شغالة بيه.
  النسخ الاحتياطية القديمة لسه بالمفتاح القديم (واللي قبل التحديث ده من غير تشفير): لو نسخة منها اتسربت،
  اعمل `reset-totp` لكل المسؤولين.

## العامل الخلفي ومميزات العيادة

- العامل بيشتغل كخدمتين: `clintra-worker@reviews` (مراجعة الكشف) و`clintra-worker@messages` (الرسايل الأوتوماتيك).
  كل نشر بيعيد تشغيلهم. للتأكد: `systemctl status clintra-worker@reviews clintra-worker@messages`، والسجل:
  `journalctl -u clintra-worker@messages`. `selftest.sh` بيتأكد إنهم شغالين وإن العامل داخل بحساب `clintra_worker`.
- مراجعة الكشف مقفولة لكل العيادات لحد ما: `REVIEW_ENABLED=true` و`REVIEW_MODEL` في ملفات `api-http.env` و`api-cli.env`
  و`api-worker.env`، ومفتاح المزوّد `REVIEW_PROVIDER_KEY` في `api-worker.env` بس. بعدها كل عيادة بتتفتح من صفحتها في
  اللوحة (كود التحقق، وتعليم إن دكتور راجع نتيجة الاختبار والعيادة وافقت كتابةً).
- الرسايل الأوتوماتيك مقفولة لحد ما يتعمل تطبيق واتساب عند Meta ويتوافق على قالبين (تأكيد وتذكير) جسمهم بياخد ستة
  قيم بالترتيب: العيادة، اليوم، الساعة، الدكتور، تليفون العيادة، لينك التأكيد. القيم في `deploy/README.md`. بعدها كل
  عيادة بتتفتح من اللوحة.
- لقفل أي واحدة فورًا لكل العيادات: `REVIEW_ENABLED=false` أو `MESSAGES_ENABLED=false` في الملفات التلاتة، وبعدين
  `systemctl restart php8.3-fpm clintra-worker@reviews clintra-worker@messages`.
