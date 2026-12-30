<?php

namespace App\Support\Reviews;

use Illuminate\Support\Facades\DB;

/**
 * A visit's review input from the server's own rows (AI.md, "Input"), read
 * under the caller's RLS: the patient's birth year and sex, the clinical
 * profile, the visit's general form and its specialty forms (label =>
 * text), and the patient's last completed visits in the clinic, newest
 * first. ReviewInputBuilder shapes it and the scrubber takes out the
 * patient's name and phone.
 */
class ReviewInputSource
{
    public function __construct(private readonly ReviewInputBuilder $builder) {}

    /** @return array<string, mixed> */
    public function input(object $visit): array
    {
        $patient = DB::table('patients')->where('id', $visit->patient_id)->first(['full_name', 'phone', 'gender', 'birth_year']);
        $profile = DB::table('patient_clinical_profiles')->where('patient_id', $visit->patient_id)
            ->first(['allergies', 'no_known_allergies', 'chronic_conditions', 'current_medications']);
        [$form, $specialty] = $this->forms($visit->id);
        $past = DB::table('visits')->where('patient_id', $visit->patient_id)->where('status', 'completed')
            ->where('id', '<>', $visit->id)->where('visit_date', '<=', $visit->visit_date)
            ->orderByDesc('visit_date')->orderByDesc('ended_at')->orderByDesc('id')
            ->limit(ReviewInputBuilder::PAST_VISITS)->get(['id', 'visit_date']);
        $pastVisits = $past->map(fn (object $row) => ['visit_date' => $row->visit_date, 'form' => $this->forms($row->id)[0]])->all();
        $today = now('Africa/Cairo')->toDateString();

        return $this->builder->build(
            ['birth_year' => $patient?->birth_year === null ? null : (int) $patient->birth_year, 'gender' => $patient?->gender],
            $profile === null ? null : [
                'allergies' => json_decode((string) $profile->allergies, true) ?? [],
                'no_known_allergies' => (bool) $profile->no_known_allergies,
                'chronic_conditions' => json_decode((string) $profile->chronic_conditions, true) ?? [],
                'current_medications' => json_decode((string) $profile->current_medications, true) ?? [],
            ],
            $form,
            $specialty,
            $pastVisits,
            $today,
            new ReviewScrubber((string) ($patient?->full_name ?? ''), array_filter([(string) ($patient?->phone ?? '')])),
        );
    }

    /**
     * An input's hash: what `changed` compares, and all a review keeps of its
     * input once it ends. It covers the facts reviewed, not the doctor's own
     * first impression: adding a suggestion to the diagnosis ("أضف للتشخيص")
     * is not a change to what was reviewed.
     */
    public static function hash(array $input): string
    {
        unset($input['doctor_impression']);

        return hash('sha256', json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * A visit's general form data, and its specialty forms' values as text.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function forms(string $visitId): array
    {
        $rows = DB::table('visit_form_data as data')
            ->join('form_definitions as form', 'form.id', '=', 'data.form_definition_id')
            ->join('specialty_templates as template', 'template.id', '=', 'form.template_id')
            ->where('data.visit_id', $visitId)->orderBy('template.key')->orderBy('data.id')
            ->get(['data.data', 'form.schema', 'template.key']);
        $general = [];
        $specialty = [];
        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true);
            if (! is_array($data)) {
                continue;
            }
            if ($row->key === 'general') {
                $general = $data;
            } else {
                $schema = json_decode((string) $row->schema, true);
                $specialty += is_array($schema) ? ReviewFormText::lines($schema, $data) : [];
            }
        }

        return [$general, $specialty];
    }
}
