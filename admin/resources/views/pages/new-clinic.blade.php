<div class="panel-shell" data-screen="new-clinic">
    <x-panel-header title="عيادة جديدة" />
    <main class="panel-main">
        @if ($errors->has('auth'))<p role="alert" class="refusal">{{ $errors->first('auth') }}</p>@endif
        <section class="detail-card" aria-labelledby="new-clinic-title">
            <h2 id="new-clinic-title">بيانات العيادة</h2>
            <form method="post" action="{{ route('panel.clinic-provision') }}" class="new-clinic-form">
                @csrf
                <label class="field" for="new-clinic-name">اسم العيادة<input class="in" id="new-clinic-name" name="org_name" value="{{ old('org_name') }}" required maxlength="255"></label>
                <div class="field">
                    <label for="new-clinic-specialty">التخصص</label>
                    <select class="in" id="new-clinic-specialty" name="org_specialty" required>
                        @foreach (App\Support\Specialties::LABELS as $key => $label)
                            <option value="{{ $key }}" @selected(old('org_specialty', 'general') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <h3>الفرع الأول</h3>
                <label class="field" for="new-location-name">اسم الفرع<input class="in" id="new-location-name" name="location_name" value="{{ old('location_name') }}" required maxlength="255"></label>
                <label class="field" for="new-location-address">عنوان الفرع<input class="in" id="new-location-address" name="location_address" value="{{ old('location_address') }}" required maxlength="500"></label>
                <label class="field" for="new-location-phone">رقم تليفون الفرع<input class="in" id="new-location-phone" name="location_phone" value="{{ old('location_phone') }}" type="tel" dir="ltr" required pattern="\+[1-9][0-9]{1,14}" placeholder="+20…"></label>
                <h3>الطبيب الأول</h3>
                <label class="field" for="new-doctor-name">اسم الطبيب<input class="in" id="new-doctor-name" name="practitioner_full_name" value="{{ old('practitioner_full_name') }}" required maxlength="255"></label>
                <label class="field" for="new-doctor-title">لقب الطبيب<input class="in" id="new-doctor-title" name="practitioner_title" value="{{ old('practitioner_title') }}" required maxlength="255"></label>
                <label class="field" for="new-doctor-syndicate">رقم النقابة<input class="in" id="new-doctor-syndicate" name="practitioner_syndicate_number" value="{{ old('practitioner_syndicate_number') }}" maxlength="50"></label>
                <h3>المالك</h3>
                <label class="field" for="new-owner-name">اسم المالك<input class="in" id="new-owner-name" name="owner_name" value="{{ old('owner_name') }}" required maxlength="255"></label>
                <label class="field" for="new-owner-phone">رقم موبايل المالك<input class="in" id="new-owner-phone" name="owner_phone" value="{{ old('owner_phone') }}" type="tel" dir="ltr" required pattern="\+[1-9][0-9]{1,14}" placeholder="+20…"></label>
                @if (session('existing_owner_name'))
                    <label class="field" for="owner-existing-confirmed"><input id="owner-existing-confirmed" name="owner_existing_confirmed" type="checkbox" value="1" required> أكّد إن ده نفس الشخص</label>
                @endif
                <button class="run" type="button" data-open-step-up>إنشاء العيادة</button>
                <x-step-up id="provision-step-up" />
            </form>
        </section>
    </main>
</div>
