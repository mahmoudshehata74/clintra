<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta name="color-scheme" content="light dark">
<title>{{ $page['clinic_name'] ?? 'كلينترا' }}</title>
<style>{!! $style !!}</style>
</head>
<body>
<main class="phone">
    @if (($page['clinic_name'] ?? null) !== null)
        <header class="top"><div class="c">{{ $page['clinic_name'] }}</div>@if (($page['branch_name'] ?? null) !== null)<div class="s">{{ $page['branch_name'] }}</div>@endif</header>
    @endif
    <div class="bd">
        @if ($page['state'] !== 'ok')
            <h1 class="when">اللينك ده خلص</h1>
            @if ($phone)<p class="was">كلّم العيادة: <bdi dir="ltr">{{ $phone }}</bdi></p>@endif
        @elseif ($page['response'] === 'coming')
            <h1 class="when">تمام، مستنيينك</h1>
            <p class="was">{{ $when }}</p>
            <form method="post"><input type="hidden" name="response" value="postpone"><button class="big o" type="submit">عايز أأجّل</button></form>
        @elseif ($page['response'] === 'postpone')
            <h1 class="when">وصلنا طلبك</h1>
            <p class="was">العيادة هتكلمك تحدد ميعاد تاني. ميعادك محجوز لحد ما نكلمك.</p>
            <form method="post"><input type="hidden" name="response" value="coming"><button class="big o" type="submit">خلاص، هاجي في ميعادي</button></form>
        @else
            <p class="cap">ميعادك</p>
            <h1 class="when">{{ $day }}@if ($time)<br>{{ $time }}@endif</h1>
            <form method="post"><input type="hidden" name="response" value="coming"><button class="big" type="submit">هاجي</button></form>
            <form method="post"><input type="hidden" name="response" value="postpone"><button class="big o" type="submit">عايز أأجّل</button></form>
            @if ($phone)<p class="was">لو محتاج تكلّمنا: <bdi dir="ltr">{{ $phone }}</bdi></p>@endif
        @endif
    </div>
</main>
</body>
</html>
