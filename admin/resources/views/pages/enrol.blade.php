<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>تفعيل حساب مسؤول — إدارة كلينترا</title>
    <link rel="stylesheet" href="{{ asset('fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('panel.css') }}">
    <script src="{{ asset('panel.js') }}" defer></script>
</head>
<body class="minted-page">
    <main class="minted-backdrop">
        <div class="install-scr enrol-card" data-screen="enrol" data-enrol-stage="{{ $stage }}">
            <div class="install-hero"><span class="logo" aria-hidden="true">C</span><p class="brand-name" dir="ltr">Clintra</p><h1>تفعيل حساب مسؤول</h1></div>
            @if ($stage === 'token')
            <form action="{{ route('panel.enrol-start') }}" method="post">
                @csrf
                <div class="install-body">
                    <p>افتح الرابط اللي وصلك من المسؤول على الجهاز ده. لو الخانة فاضية، الصق الجزء اللي بعد علامة # في الرابط.</p>
                    <label class="field" for="enrol-token">رمز الرابط<input class="in" id="enrol-token" name="token" dir="ltr" autocomplete="off" maxlength="200" required data-enrol-token></label>
                </div>
                <div class="install-foot"><button class="run" type="submit">متابعة</button></div>
            </form>
            @elseif ($stage === 'form')
            <form action="{{ route('panel.enrol-complete') }}" method="post">
                @csrf
                <input type="hidden" name="token" value="{{ $token }}">
                <div class="install-body">
                    @isset($error)<div role="alert" class="refusal">{{ $error }}</div>@endisset
                    <p>أهلاً {{ $name }}، الحساب ده لـ <bdi dir="ltr">{{ $email }}</bdi>.</p>
                    <h2>1. فعّل كود التحقق</h2>
                    <p class="hint">امسح الكود ده بتطبيق التحقق (زي Google Authenticator)، أو اكتب المفتاح بإيدك.</p>
                    <img class="enrol-qr" src="{{ $qr }}" alt="كود QR لتطبيق التحقق">
                    <output class="minted-code enrol-secret" dir="ltr" data-enrol-secret>{{ $secret }}</output>
                    <h2>2. اختار كلمة السر</h2>
                    <label class="field" for="enrol-password">كلمة السر<input class="in" id="enrol-password" name="password" type="password" autocomplete="new-password" minlength="12" required></label>
                    <label class="field" for="enrol-password-confirmation">كرّر كلمة السر<input class="in" id="enrol-password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required></label>
                    <label class="field" for="enrol-otp">كود التحقق من التطبيق<input class="in" id="enrol-otp" name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" dir="ltr" autocomplete="one-time-code" required></label>
                    <p class="hint">الرابط شغال لحد <bdi dir="ltr">{{ (new DateTimeImmutable($expires_at))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i') }}</bdi>، وبيقفل بعد 5 أكواد غلط.</p>
                </div>
                <div class="install-foot"><button class="run" type="submit">تفعيل الحساب</button></div>
            </form>
            @elseif ($stage === 'done')
            <div class="install-body">
                <p role="status" class="notice">اتفعّل الحساب <bdi dir="ltr">{{ $email }}</bdi>.</p>
                <h2>أكواد الاسترجاع</h2>
                <p>احفظ الأكواد دي في مكان آمن دلوقتي؛ بتظهر مرة واحدة بس. كل كود بيدخلك مرة واحدة لو التطبيق ضاع.</p>
                <ol class="recovery-codes" dir="ltr" data-recovery-codes>@foreach ($codes as $code)<li>{{ $code }}</li>@endforeach</ol>
                <a class="run" href="{{ route('filament.admin.auth.login') }}">تسجيل الدخول</a>
            </div>
            @else
            <div class="install-body">
                <div role="alert" class="refusal">{{ $error }}</div>
            </div>
            @endif
        </div>
    </main>
</body>
</html>
