<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>رابط تفعيل المسؤول — إدارة كلينترا</title>
    <link rel="stylesheet" href="{{ asset('fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('panel.css') }}">
    <script src="{{ asset('panel.js') }}" defer></script>
</head>
<body class="minted-page">
    <main class="minted-backdrop">
        <dialog class="step-up minted-dialog" open aria-labelledby="link-title">
            <div class="install-hero"><h1 id="link-title">رابط التفعيل جاهز</h1></div>
            <div class="install-body">
                @if ($email)<p>للمسؤول <bdi dir="ltr">{{ $email }}</bdi></p>@endif
                <output class="minted-code enrolment-link" dir="ltr" data-minted-code>{{ $link }}</output>
                <p>الرابط ده بيظهر مرة واحدة بس، ويشتغل مرة واحدة خلال 24 ساعة. ابعته للمسؤول الجديد بنفسك؛ هو اللي هيختار كلمة السر ويفعّل كود التحقق.</p>
                <button class="run" type="button" data-copy-code data-copied="اتنسخ الرابط">نسخ الرابط</button>
                <a class="quiet" href="{{ route('filament.admin.pages.admins') }}">الرجوع للمسؤولين</a>
            </div>
        </dialog>
    </main>
</body>
</html>
