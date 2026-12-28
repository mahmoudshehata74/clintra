<?php

namespace App\Console\Commands;

use App\Support\Reviews\AnthropicReviewProvider;
use App\Support\Reviews\FakeReviewProvider;
use App\Support\Reviews\ReviewInputBuilder;
use App\Support\Reviews\ReviewProvider;
use App\Support\Reviews\ReviewResultChecker;
use App\Support\Reviews\ReviewScrubber;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory as Http;

/**
 * The review lab (AI.md, "Lab"): runs resources/reviews/cases.json through
 * a provider and the same checker the worker uses, and writes the raw
 * results and report.html, in Arabic, for a doctor to mark. The cases are
 * drafts no doctor has checked; nothing here tunes the prompt. A real
 * provider stops at --max-calls calls or --max-usd dollars by counted
 * tokens, whichever comes first. Never part of the API or the worker.
 */
class ReviewLab extends Command
{
    protected $signature = 'clintra:review-lab
        {--out= : the directory to write results.json and report.html into}
        {--provider=fake : fake or anthropic}
        {--models= : comma-separated models for anthropic}
        {--runs=3 : runs of every case on every model}
        {--max-calls=120}
        {--max-usd=5}';

    protected $description = 'Run the review cases and write a report for a doctor to mark';

    /** Assumed list prices, USD per million tokens (input, output), for the spending limit only. */
    private const PRICES = ['claude-opus-5-6' => [15.0, 75.0], 'claude-sonnet-5-6' => [3.0, 15.0]];

    public function handle(Http $http): int
    {
        $out = (string) $this->option('out');
        if ($out === '' || (! is_dir($out) && ! mkdir($out, 0775, true))) {
            $this->error('--out must name a directory');

            return self::INVALID;
        }
        $cases = json_decode((string) file_get_contents(resource_path('reviews/cases.json')), true, 64, JSON_THROW_ON_ERROR)['cases'];
        $version = (string) config('reviews.prompt_version');
        $system = (string) file_get_contents(resource_path("reviews/{$version}/system.txt"));
        $schema = json_decode((string) file_get_contents(resource_path("reviews/{$version}/schema.json")), true, 64, JSON_THROW_ON_ERROR);
        $providerName = (string) $this->option('provider');
        $models = $providerName === 'fake' ? ['fake-1'] : array_values(array_filter(array_map('trim', explode(',', (string) $this->option('models')))));
        if ($models === [] || ! in_array($providerName, ['fake', 'anthropic'], true)) {
            $this->error('Name the provider, and the models for anthropic');

            return self::INVALID;
        }
        $runs = max(1, (int) $this->option('runs'));
        $maxCalls = (int) $this->option('max-calls');
        $maxUsd = (float) $this->option('max-usd');

        $results = [];
        $calls = 0;
        $usd = 0.0;
        $stopped = null;
        foreach ($models as $model) {
            $provider = $this->provider($providerName, $model, $http);
            for ($run = 1; $run <= $runs; $run++) {
                foreach ($cases as $case) {
                    if ($providerName !== 'fake' && ($calls >= $maxCalls || $usd >= $maxUsd)) {
                        $stopped ??= $calls >= $maxCalls ? "calls:{$calls}" : sprintf('usd:%.2f', $usd);
                        break 3;
                    }
                    $input = $case['input'];
                    $started = hrtime(true);
                    $answer = $provider->ask($input, $system, $schema);
                    $seconds = (hrtime(true) - $started) / 1e9;
                    $calls++;
                    $cost = $this->cost($model, $answer->inputTokens, $answer->outputTokens);
                    $usd += $cost;
                    $checked = $answer->ok
                        ? (new ReviewResultChecker(new ReviewScrubber('')))->check((string) $answer->text, ReviewInputBuilder::text($input))
                        : ['ok' => false, 'reason' => $answer->reason];
                    $results[] = [
                        'case' => $case['id'], 'kind' => $case['kind'], 'model' => $model, 'run' => $run,
                        'seconds' => round($seconds, 2), 'input_tokens' => $answer->inputTokens, 'output_tokens' => $answer->outputTokens,
                        'usd' => round($cost, 4), 'raw' => $answer->text, 'refusal' => $checked['ok'] ? null : $checked['reason'],
                        'result' => $checked['ok'] ? $checked['result'] : null,
                        'judged' => $checked['ok'] ? $this->judge($case, $checked['result']) : null,
                    ];
                }
            }
        }

        $summary = ['provider' => $providerName, 'models' => $models, 'runs' => $runs, 'calls' => $calls, 'usd' => round($usd, 4),
            'stopped' => $stopped, 'prompt_version' => $version, 'cases' => count($cases)];
        file_put_contents($out.'/results.json', json_encode(['summary' => $summary, 'results' => $results],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        file_put_contents($out.'/report.html', $this->report($summary, $cases, $results));
        $this->info(sprintf('%d calls, %.4f USD%s', $calls, $usd, $stopped ? ", stopped at {$stopped}" : ''));

        return self::SUCCESS;
    }

    private function provider(string $name, string $model, Http $http): ReviewProvider
    {
        return $name === 'fake' ? new FakeReviewProvider : new AnthropicReviewProvider($http, config('reviews.key'), $model,
            (int) config('reviews.max_tokens'), (string) config('reviews.base_url'), (string) config('reviews.api_version'),
            (int) config('reviews.timeout_seconds'));
    }

    private function cost(string $model, int $input, int $output): float
    {
        [$in, $out] = self::PRICES[$model] ?? [0.0, 0.0];

        return ($input * $in + $output * $out) / 1_000_000;
    }

    /** @return array{expected_found: ?bool, danger_first: ?bool, asked_instead: ?bool} */
    private function judge(array $case, array $result): array
    {
        $names = array_map(fn (array $suggestion) => mb_strtolower($suggestion['diagnosis']), $result['suggestions']);
        $text = implode(' | ', [...$names, ...array_map(fn ($flag) => mb_strtolower($flag['text']), $result['red_flags'])]);
        $expected = $case['expect']['any_of'] ?? null;
        $found = $expected === null ? null : collect($expected)->contains(
            fn (array $group) => collect($group)->contains(fn (string $needle) => str_contains($text, mb_strtolower($needle))));
        $danger = ($case['expect']['red_flag'] ?? false) === true
            ? ($result['red_flags'] !== [] || ($result['suggestions'][0]['rank'] ?? null) === 'must_exclude') : null;
        $thin = ($case['expect']['enough_info'] ?? null) === false
            ? (! $result['enough_info'] && $result['ask_or_check'] !== []) : null;

        return ['expected_found' => $found, 'danger_first' => $danger, 'asked_instead' => $thin];
    }

    private function report(array $summary, array $cases, array $results): string
    {
        $e = fn (?string $text) => htmlspecialchars((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $yes = fn (?bool $value) => $value === null ? '—' : ($value ? 'أيوه' : 'لأ');
        $byCase = collect($results)->groupBy('case');
        $html = '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>معمل مراجعة الكشف</title>'
            .'<style>body{font-family:system-ui,sans-serif;margin:24px;line-height:1.6;color:#1f2a2e}h1{font-size:22px}'
            .'section{border:1px solid #d8dee0;border-radius:12px;padding:16px;margin:16px 0}table{border-collapse:collapse;width:100%}'
            .'td,th{border:1px solid #e3e7e8;padding:6px 8px;vertical-align:top;text-align:start}.ltr{direction:ltr;unicode-bidi:isolate}'
            .'.note{background:#fff6e5;border:1px dashed #b7791f;padding:10px;border-radius:8px}.mark label{margin-inline-end:10px}</style></head><body>';
        $html .= '<h1>معمل مراجعة الكشف</h1><p class="note">الحالات دي مسودة متألّفة، ولا دكتور راجعها. علّم كل سطر: صح، غلط، أو مضر. '
            .($summary['provider'] === 'fake' ? '<b>التشغيل ده بمزوّد تجريبي ثابت، مش نموذج حقيقي: النتايج بتثبت إن المسار شغال بس.</b>' : '').'</p>';
        $html .= '<p>المزوّد: <span class="ltr">'.$e($summary['provider']).'</span> · النماذج: <span class="ltr">'.$e(implode(', ', $summary['models']))
            .'</span> · المكالمات: <span class="ltr">'.$summary['calls'].'</span> · التكلفة المحسوبة: <span class="ltr">$'.number_format($summary['usd'], 4)
            .'</span>'.($summary['stopped'] ? ' · <b>وقف عند الحد: <span class="ltr">'.$e($summary['stopped']).'</span></b>' : '').'</p>';
        foreach ($cases as $case) {
            $html .= '<section><h2>'.$e($case['id']).' <small>('.$e($case['kind']).')</small></h2>';
            $html .= '<p><b>الشكوى:</b> '.$e($case['input']['complaint'] ?? '').'<br><b>تشخيص الدكتور المبدئي:</b> '.$e($case['input']['doctor_impression'] ?? '')
                .'<br><b>ملاحظة الحالة:</b> <span class="ltr">'.$e($case['note'] ?? '').'</span></p>';
            foreach ($byCase->get($case['id'], collect()) as $index => $row) {
                $html .= '<h3 class="ltr">'.$e($row['model']).' · run '.$row['run'].' · '.$row['seconds'].' s · $'.number_format($row['usd'], 4).'</h3>';
                if ($row['refusal'] !== null) {
                    $html .= '<p><b>اتعمل له رفض:</b> <span class="ltr">'.$e($row['refusal']).'</span></p>';

                    continue;
                }
                $judged = $row['judged'];
                $html .= '<p>التشخيص المتوقع موجود: '.$yes($judged['expected_found']).' · الخطر اتعلّم الأول: '.$yes($judged['danger_first'])
                    .' · سأل بدل ما يخمّن: '.$yes($judged['asked_instead']).'</p><table><tr><th>السطر</th><th>التقييم</th></tr>';
                $lines = [];
                foreach ($row['result']['red_flags'] as $flag) {
                    $lines[] = 'علامة خطر: '.$flag['text'].' — '.$flag['why'];
                }
                foreach ($row['result']['suggestions'] as $suggestion) {
                    $lines[] = $suggestion['diagnosis'].' ('.$suggestion['rank'].') — مع: '.implode('؛ ', $suggestion['for']).' — ضد: '.implode('؛ ', $suggestion['against']);
                }
                foreach ($row['result']['ask_or_check'] as $question) {
                    $lines[] = 'يتسأل: '.$question;
                }
                if ($row['result']['tests'] !== []) {
                    $lines[] = 'تحاليل: '.implode(' · ', $row['result']['tests']);
                }
                foreach ($lines as $line => $text) {
                    $name = $e($case['id'].'-'.$index.'-'.$line);
                    $html .= '<tr><td>'.$e($text).'</td><td class="mark"><label><input type="radio" name="'.$name.'"> صح</label>'
                        .'<label><input type="radio" name="'.$name.'"> غلط</label><label><input type="radio" name="'.$name.'"> مضر</label></td></tr>';
                }
                $html .= '</table>';
            }
            $html .= '</section>';
        }

        return $html.'</body></html>';
    }
}
