@php
    $cairo = new DateTimeZone('Africa/Cairo');
    $time = fn (string $at) => (new DateTimeImmutable($at))->setTimezone($cairo)->format('Y-m-d H:i');
@endphp
<div class="panel-shell" data-screen="admins">
    <x-panel-header title="المسؤولين" />
    <main class="panel-main">
        @if (session('notice'))<p role="status" class="notice">{{ session('notice') }}</p>@endif
        @if ($errors->has('auth'))<p role="alert" class="refusal">{{ $errors->first('auth') }}</p>@endif
        @if ($error)<p role="alert" class="refusal">{{ $error }}</p>@endif
        <section class="detail-card" aria-labelledby="add-admin-title">
            <h2 id="add-admin-title">إضافة مسؤول</h2>
            <p class="hint">المسؤول الجديد بيختار كلمة السر ويفعّل كود التحقق بنفسه من رابط بيشتغل مرة واحدة خلال 24 ساعة. ابعت الرابط ليه بنفسك.</p>
            @if ($activeAdminCount >= 2)<p class="hint" data-approval-needed>الإضافة محتاجة موافقة مسؤول تاني قبل ما يظهر الرابط.</p>@endif
            <form method="post" action="{{ route('panel.admin-create') }}" class="new-clinic-form">
                @csrf
                <label class="field" for="admin-email">البريد الإلكتروني<input class="in" id="admin-email" name="email" type="email" dir="ltr" value="{{ old('email') }}" required maxlength="254"></label>
                <label class="field" for="admin-name">الاسم<input class="in" id="admin-name" name="name" value="{{ old('name') }}" required maxlength="120"></label>
                <button class="run" type="button" data-open-step-up>{{ $activeAdminCount >= 2 ? 'طلب إضافة المسؤول' : 'إضافة المسؤول' }}</button>
                <x-step-up id="admin-create-step-up" />
            </form>
        </section>
        @if ($requests !== [])
        <section class="detail-card" aria-labelledby="admin-requests-title">
            <h2 id="admin-requests-title">طلبات مستنية موافقة</h2>
                @foreach ($requests as $request)
                <div class="approval-row" data-admin-request="{{ $request['id'] }}">
                    <span>{{ $request['name'] }} <bdi dir="ltr">{{ $request['email'] }}</bdi> — طلبه {{ $request['requested_by_name'] }}، لحد <bdi dir="ltr">{{ $time($request['expires_at']) }}</bdi></span>
                    @if ($request['can_approve'])
                    <form method="post" action="{{ route('panel.admin-approve', ['approval' => $request['id']]) }}">
                        @csrf
                        <button class="run" type="button" data-open-step-up>الموافقة</button>
                        <x-step-up id="admin-approve-{{ $request['id'] }}" />
                    </form>
                    @else
                    <span class="hint">مستني موافقة مسؤول تاني</span>
                    @endif
                </div>
                @endforeach
        </section>
        @endif
        <div class="table-scroll responsive-table" role="region" aria-label="المسؤولين"><table aria-label="المسؤولين"><thead><tr><th>الاسم</th><th>البريد</th><th>الحالة</th><th>اتضاف</th></tr></thead><tbody>
        @foreach ($admins as $admin)
            <tr data-admin-id="{{ $admin['id'] }}"><td data-label="الاسم">{{ $admin['name'] }}</td><td data-label="البريد"><bdi dir="ltr">{{ $admin['email'] }}</bdi></td>
            <td data-label="الحالة" data-admin-status="{{ $admin['status'] }}">@if ($admin['status'] === 'active')شغال@elseif ($admin['link_expires_at'])مستني التفعيل، الرابط شغال لحد <bdi dir="ltr">{{ $time($admin['link_expires_at']) }}</bdi>@elseالرابط خلص، ضيفه تاني لرابط جديد@endif</td>
            <td data-label="اتضاف"><bdi dir="ltr">{{ $time($admin['created_at']) }}</bdi>{{ $admin['created_via'] === 'cli' ? ' (سطر الأوامر)' : '' }}</td></tr>
        @endforeach
        </tbody></table></div>
    </main>
</div>
