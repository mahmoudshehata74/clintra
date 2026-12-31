<div class="panel-shell" data-screen="clinic">
    <x-panel-header title="العيادة" :heading="$clinic === null" />
    <main class="panel-main">
        @if (session('notice'))<p role="status" class="notice">{{ session('notice') }}</p>@endif
        @if ($errors->has('auth'))<p role="alert" class="refusal">{{ $errors->first('auth') }}</p>@endif
        @if ($error)<p role="alert" class="refusal">{{ $error }}</p>@endif
        @if ($clinic)
            <section class="detail-card clinic-summary" aria-labelledby="clinic-name">
                <div class="clinic-title"><h1 id="clinic-name" data-clinic-name>{{ $clinic['name'] }}</h1><span class="state-chip {{ $clinic['disabled_at'] ? '' : 'state-chip-success' }}" data-clinic-state>{{ $clinic['disabled_at'] ? 'موقوفة' : 'شغّالة' }}</span></div>
                <p>التخصص: <span data-clinic-specialty>{{ App\Support\Specialties::label($clinic['specialty'] ?? 'general') }}</span></p>
                @if ($clinic['disabled_at'])<p data-disabled-reason>موقوفة من <bdi dir="ltr">{{ (new DateTimeImmutable($clinic['disabled_at']))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i') }}</bdi> — السبب: {{ $clinic['disabled_reason'] }}</p>@endif
                @if ($attachmentUsage)<p data-attachment-usage>المرفقات: <bdi dir="ltr">{{ App\Support\Bytes::words($attachmentUsage['used']) }}</bdi> من <bdi dir="ltr">{{ App\Support\Bytes::words($attachmentUsage['quota']) }}</bdi>@if ($attachmentUsage['used'] >= $attachmentUsage['quota']) — <strong>المساحة خلصت</strong>@endif</p>@endif
                <a class="text-link" href="{{ route('filament.admin.pages.admin-log', ['org_id'=>$clinic['id']]) }}">سجل الإدارة للعيادة</a>
            </section>
            <section class="detail-card location-card" aria-labelledby="clinic-locations"><h2 id="clinic-locations">الفروع ({{ count($clinic['locations']) }})</h2><ul>@forelse ($clinic['locations'] as $location)<li data-location-name>{{ $location['name'] }}</li>@empty<li>مفيش فروع</li>@endforelse</ul></section>
            <section class="detail-card" aria-labelledby="clinic-practitioners">
                <h2 id="clinic-practitioners">الأطباء ({{ count($clinic['practitioners']) }})</h2>
                @php($locationNames = array_column($clinic['locations'], 'name', 'id'))
                @forelse ($clinic['practitioners'] as $practitioner)
                    <div class="device-row" data-practitioner-id="{{ $practitioner['id'] }}">
                        <span><small>الاسم</small>{{ $practitioner['full_name'] }}</span>
                        <span><small>اللقب أو التخصص</small>{{ $practitioner['title'] ?: '—' }}</span>
                        <span><small>رقم النقابة</small><bdi dir="ltr">{{ $practitioner['syndicate_number'] ?: '—' }}</bdi></span>
                        <span><small>الفروع</small>{{ collect($practitioner['location_ids'])->map(fn ($id) => $locationNames[$id] ?? '')->filter()->join('، ') ?: '—' }}</span>
                        <span><small>الحالة</small>{{ $practitioner['is_active'] ? 'نشط' : 'غير نشط' }}</span>
                        <form method="post" action="{{ route('panel.practitioner-state', ['org'=>$clinic['id'], 'practitioner'=>$practitioner['id']]) }}">@csrf
                            <input type="hidden" name="active" value="{{ $practitioner['is_active'] ? '0' : '1' }}">
                            <button class="run {{ $practitioner['is_active'] ? 'run-danger' : '' }}" type="button" data-open-step-up>{{ $practitioner['is_active'] ? 'إيقاف الطبيب' : 'تشغيل الطبيب' }}</button>
                            <x-step-up id="practitioner-state-{{ $practitioner['id'] }}" />
                        </form>
                    </div>
                @empty <p>مفيش أطباء</p> @endforelse
                <form method="post" action="{{ route('panel.practitioner-add', ['org'=>$clinic['id']]) }}" class="practitioner-add-form">
                    @csrf
                    <h3>إضافة طبيب</h3>
                    <label class="field" for="practitioner-name">الاسم<input class="in" id="practitioner-name" name="full_name" required maxlength="255"></label>
                    <label class="field" for="practitioner-title">اللقب أو التخصص<input class="in" id="practitioner-title" name="title" maxlength="255"></label>
                    <label class="field" for="practitioner-syndicate">رقم النقابة<input class="in" id="practitioner-syndicate" name="syndicate_number" maxlength="50"></label>
                    <fieldset class="field"><legend>الفروع</legend>
                        @foreach ($clinic['locations'] as $location)
                            <label><input type="checkbox" name="location_ids[]" value="{{ $location['id'] }}"> {{ $location['name'] }}</label>
                        @endforeach
                    </fieldset>
                    <button class="run" type="button" data-open-step-up>إضافة طبيب</button>
                    <x-step-up id="practitioner-step-up" />
                </form>
            </section>
            <section class="detail-card" aria-labelledby="clinic-devices"><h2 id="clinic-devices">الأجهزة</h2>
                @forelse ($devices as $device)
                    <div class="device-row" data-device-id="{{ $device['id'] }}">
                        <span><small>الفرع</small>{{ $device['location_name'] }}</span>
                        <span><small>السلسلة</small><bdi dir="ltr">{{ $device['series'] }}</bdi></span>
                        <span><small>التسجيل</small><bdi dir="ltr">{{ (new DateTimeImmutable($device['registered_at']))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i') }}</bdi></span>
                        <span><small>آخر مزامنة</small>@if ($device['last_sync_at'])<bdi dir="ltr">{{ (new DateTimeImmutable($device['last_sync_at']))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i') }}</bdi>@else لسه @endif</span>
                        <span><small>الحالة</small>{{ $device['revoked_at'] ? 'ملغي' : 'نشط' }}</span>
                        @unless ($device['revoked_at'])
                            <form method="post" action="{{ route('panel.device-revoke', ['org'=>$clinic['id'],'device'=>$device['id']]) }}">@csrf
                                <button type="button" class="run run-danger" data-open-step-up>إلغاء الجهاز</button>
                                <x-step-up id="revoke-{{ $device['id'] }}" />
                            </form>
                        @endunless
                    </div>
                @empty <p>مفيش أجهزة</p> @endforelse
            </section>
            <section class="detail-card" aria-labelledby="clinic-codes"><h2 id="clinic-codes">أكواد التفعيل</h2>
                <div class="code-actions">
                    @foreach (['device'=>'طلب كود تفعيل جهاز','owner_recovery'=>'طلب كود استرجاع للمالك'] as $purpose=>$label)
                        <form method="post" action="{{ route('panel.code-request', ['org'=>$clinic['id']]) }}">@csrf
                            <input type="hidden" name="purpose" value="{{ $purpose }}">
                            <label class="field" for="code-location-{{ $purpose }}">الفرع
                                <select class="in" id="code-location-{{ $purpose }}" name="location_id" required>
                                    <option value="">اختار الفرع</option>
                                    @foreach ($clinic['locations'] as $location)<option value="{{ $location['id'] }}">{{ $location['name'] }}</option>@endforeach
                                </select>
                            </label>
                            <button class="run" type="button" data-open-step-up>{{ $label }}</button>
                            <x-step-up id="request-{{ $purpose }}" />
                        </form>
                    @endforeach
                </div>
            </section>
            <section class="detail-card" aria-labelledby="clinic-approvals"><h2 id="clinic-approvals">طلبات مستنية موافقة</h2>
                @forelse ($approvals as $approval)
                    <div class="approval-row" data-approval-id="{{ $approval['id'] }}">
                        <span>{{ $approval['purpose'] === 'device' ? 'كود تفعيل جهاز' : 'كود استرجاع للمالك' }} — {{ $approval['location_name'] }}</span>
                        <bdi dir="ltr">{{ (new DateTimeImmutable($approval['expires_at']))->setTimezone(new DateTimeZone('Africa/Cairo'))->format('Y-m-d H:i') }}</bdi>
                        @if ($approval['can_approve'])
                            <form method="post" action="{{ route('panel.code-approve', ['org'=>$clinic['id'],'approval'=>$approval['id']]) }}">@csrf
                                <button class="run" type="button" data-open-step-up>موافقة</button>
                                <x-step-up id="approve-{{ $approval['id'] }}" />
                            </form>
                        @endif
                    </div>
                @empty <p>مفيش طلبات مستنية موافقة</p> @endforelse
            </section>
            @if ($reviewUsage)
                @php($reviewModes = ['off' => 'مقفول', 'silent' => 'صامت', 'visible' => 'ظاهر'])
                <section class="detail-card" aria-labelledby="clinic-reviews" data-review-settings>
                    <div class="clinic-title"><h2 id="clinic-reviews">مساعد الـAI</h2><span class="state-chip {{ $reviewUsage['mode'] === 'off' ? '' : 'state-chip-success' }}" data-review-mode>{{ $reviewModes[$reviewUsage['mode']] ?? 'مقفول' }}</span></div>
                    <form method="post" action="{{ route('panel.review-settings', ['org'=>$clinic['id']]) }}" class="review-settings-form">
                        @csrf
                        <fieldset class="field"><legend>الوضع</legend>
                            @foreach ($reviewModes as $value => $label)
                                <label><input type="radio" name="mode" value="{{ $value }}" @checked($reviewUsage['mode'] === $value)> {{ $label }}</label>
                            @endforeach
                            <p class="hint">صامت: المراجعة بتظهر بعد قفل الزيارة، والدكتور يقيّمها. ظاهر: بتظهر للدكتور أثناء الكشف.</p>
                        </fieldset>
                        <label class="field" for="review-cap">الحد الشهري<input class="in" id="review-cap" name="monthly_cap" type="number" inputmode="numeric" min="0" max="100000" required value="{{ $reviewUsage['monthly_cap'] }}"><span class="hint">مراجعات للعيادة كلها</span></label>
                        @php($reviewMonths = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'])
                        <p data-review-usage>استخدام الشهر ده: {{ $reviewMonths[(int) (new DateTimeImmutable('now', new DateTimeZone('Africa/Cairo')))->format('n') - 1] }} · <bdi dir="ltr">{{ $reviewUsage['month_count'] }}</bdi> من <bdi dir="ltr">{{ $reviewUsage['monthly_cap'] }}</bdi> · <bdi dir="ltr">{{ number_format($reviewUsage['month_tokens']) }}</bdi> توكن</p>
                        <fieldset class="field"><legend>قبل الفتح</legend>
                            @if ($reviewUsage['mode'] === 'off')
                                <label><input type="checkbox" name="confirmed" value="1" data-review-confirmed> دكتور راجع نتيجة الاختبار، والعيادة وافقت كتابةً</label>
                            @else
                                <p data-review-confirmed-done>دكتور راجع نتيجة الاختبار، والعيادة وافقت كتابةً — <strong>اتعمل</strong></p>
                            @endif
                        </fieldset>
                        <button class="run" type="button" data-open-step-up>احفظ</button>
                        <p class="hint">محتاج كود التحقق</p>
                        <x-step-up id="review-step-up" />
                    </form>
                </section>
            @endif
            @if ($messageUsage)
                <section class="detail-card" aria-labelledby="clinic-messages" data-message-settings>
                    <div class="clinic-title"><h2 id="clinic-messages">الرسايل الأوتوماتيك</h2><span class="state-chip {{ $messageUsage['enabled'] ? 'state-chip-success' : '' }}" data-message-state>{{ $messageUsage['enabled'] ? 'شغالة' : 'مقفولة' }}</span></div>
                    <form method="post" action="{{ route('panel.message-settings', ['org'=>$clinic['id']]) }}" class="review-settings-form">
                        @csrf
                        <fieldset class="field"><legend>الإرسال</legend>
                            <p class="hint">من رقم Clintra الرسمي على واتساب</p>
                            <label><input type="radio" name="enabled" value="0" @checked(! $messageUsage['enabled'])> مقفول</label>
                            <label><input type="radio" name="enabled" value="1" @checked($messageUsage['enabled'])> شغال</label>
                        </fieldset>
                        <fieldset class="field"><legend>تأكيد الحجز</legend>
                            <p class="hint">بعد الحجز بدقيقتين</p>
                            <label><input type="radio" name="confirmation" value="0" @checked(! $messageUsage['confirmation'])> لأ</label>
                            <label><input type="radio" name="confirmation" value="1" @checked($messageUsage['confirmation'])> أيوه</label>
                        </fieldset>
                        <fieldset class="field"><legend>تذكير بكرة</legend>
                            <p class="hint">الساعة 6 المغرب قبل الميعاد بيوم</p>
                            <label><input type="radio" name="reminder" value="0" @checked(! $messageUsage['reminder'])> لأ</label>
                            <label><input type="radio" name="reminder" value="1" @checked($messageUsage['reminder'])> أيوه</label>
                        </fieldset>
                        <fieldset class="field"><legend>الدور للمرضى</legend>
                            <p class="hint">لينك الدور لحجز نفس اليوم، و"دورك قرّب"، و"الدكتور اتأخر"</p>
                            <label><input type="radio" name="turn" value="0" @checked(! $messageUsage['turn'])> لأ</label>
                            <label><input type="radio" name="turn" value="1" @checked($messageUsage['turn'])> أيوه</label>
                        </fieldset>
                        <label class="field" for="message-cap">الحد الشهري<input class="in" id="message-cap" name="monthly_cap" type="number" inputmode="numeric" min="0" max="100000" required value="{{ $messageUsage['monthly_cap'] }}"><span class="hint">رسايل للعيادة كلها</span></label>
                        <p data-message-usage>اتبعت الشهر ده: <bdi dir="ltr">{{ $messageUsage['month_sent'] }}</bdi> من <bdi dir="ltr">{{ $messageUsage['monthly_cap'] }}</bdi></p>
                        <button class="run" type="button" data-open-step-up>احفظ</button>
                        <p class="hint">محتاج كود التحقق</p>
                        <x-step-up id="message-step-up" />
                    </form>
                </section>
            @endif
            <section class="detail-card {{ $clinic['disabled_at'] ? '' : 'danger-card' }}" aria-labelledby="clinic-action-title">
                <h2 id="clinic-action-title">{{ $clinic['disabled_at'] ? 'تشغيل العيادة' : 'إيقاف العيادة' }}</h2>
                <p>{{ $clinic['disabled_at'] ? 'المزامنة هترجع، وكل اللي اتسجّل على الأجهزة وقت الإيقاف هيتبعت.' : 'أجهزة العيادة هتكمّل شغل على الجهاز، والمزامنة هتقف لحد ما العيادة تتشغّل تاني. مفيش أي بيانات بتتمسح.' }}</p>
                <form method="post" action="{{ route('panel.clinic-state', ['org'=>$clinic['id']]) }}" class="clinic-state-form">
                    @csrf
                    <input type="hidden" name="disabled" value="{{ $clinic['disabled_at'] ? '0' : '1' }}">
                    @unless ($clinic['disabled_at'])
                        <label class="field" for="disable-reason">سبب الإيقاف<textarea class="in" id="disable-reason" name="reason" rows="3" required maxlength="200" aria-describedby="disable-reason-count" data-disable-reason></textarea></label>
                        <output class="hint reason-count" id="disable-reason-count" for="disable-reason" dir="ltr" aria-live="polite">0/200</output>
                    @endunless
                    <button class="run {{ $clinic['disabled_at'] ? '' : 'run-danger' }}" type="button" data-open-step-up>{{ $clinic['disabled_at'] ? 'تشغيل العيادة' : 'إيقاف العيادة' }}</button>
                    <x-step-up id="clinic-step-up" />
                </form>
            </section>
        @endif
    </main>
</div>
