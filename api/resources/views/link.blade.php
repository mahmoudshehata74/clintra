<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<meta name="color-scheme" content="light dark">
@if ($turn !== null && $turn['refresh'] !== null)
<meta http-equiv="refresh" content="{{ $turn['refresh'] }};url={{ $self }}">
@endif
<title>{{ $page['clinic_name'] ?? 'كلينترا' }}</title>
<style>{!! $style !!}</style>
</head>
<body>
<main class="phone">
    @if (($page['clinic_name'] ?? null) !== null)
        <header class="top"><div class="c">{{ $page['clinic_name'] }}</div>@if (($page['branch_name'] ?? null) !== null)<div class="s">{{ $page['branch_name'] }}</div>@endif</header>
    @endif
    <div class="bd">
        @if ($page['state'] !== 'ok' || ($turn !== null && $turn['state'] === 'gone'))
            <h1 class="when">اللينك ده خلص</h1>
            @if ($phone)<p class="was">كلّم العيادة: <bdi dir="ltr">{{ $phone }}</bdi></p>@endif
        @elseif ($turn !== null)
            @if ($turn['ahead'] !== null)
                <h1 class="ahead {{ $turn['ahead_class'] }}"><span>قدامك</span><b class="num">{{ $turn['ahead'] }}</b></h1>
            @else
                <h1 class="big2 {{ $turn['big_class'] }}">{{ $turn['big'] }}</h1>
            @endif
            @if ($turn['ahead'] !== null || in_array($turn['state'], ['next', 'your_turn'], true))
                <div class="line {{ $turn['ahead_class'] === 'near' || $turn['state'] === 'next' || $turn['state'] === 'your_turn' ? 'near' : '' }}" aria-hidden="true">@for ($i = 0; $i < min($turn['dots'], 8); $i++)<i></i>@endfor<i class="me"></i></div>
            @endif
            @if ($turn['eta'])<p class="eta num">{{ $turn['eta'] }}</p>@endif
            @if ($turn['line'])<p class="was">{{ $turn['line'] }}</p>@endif
            @if ($turn['phone_line'] && $phone)<p class="was">{{ $turn['phone_line'] }}<bdi dir="ltr" class="num">{{ $phone }}</bdi></p>@endif
            @if ($turn['note'])<p class="was">{{ $turn['note'] }}</p>@endif
            @foreach ($turn['buttons'] as [$value, $label, $class])
                <form method="post"><input type="hidden" name="response" value="{{ $value }}"><button class="{{ $class }}" type="submit">{{ $label }}</button></form>
            @endforeach
            @if ($turn['fresh'] !== null)
                <p class="fresh">{{ $turn['fresh'] }}@if ($turn['fresh_phone'] && $phone)<bdi dir="ltr" class="num">{{ $phone }}</bdi>@endif @if ($turn['state'] !== 'done')<a href="{{ $self }}">حدّث</a>@endif</p>
            @endif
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
