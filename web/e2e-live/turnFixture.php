<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The live turn run's one fixture (turn.live.spec.ts): a confirmation link for
 * a visit of a live-test clinic, as a device makes one when it opens the
 * message, printed as its token. Only on clintra_test, only for a
 * "Live Clinic" organization.
 */
require __DIR__.'/../../api/vendor/autoload.php';
$app = require __DIR__.'/../../api/bootstrap/app.php';
try {
    $app->make(Kernel::class)->bootstrap();
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
}
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});

$db = DB::connection('pgsql_fixtures');
if ($db->selectOne('SELECT current_database() AS name')->name !== 'clintra_test') {
    throw new RuntimeException('Turn fixtures require clintra_test');
}
[, $visitId] = $argv;
$visit = $db->table('visits')->join('organizations', 'organizations.id', '=', 'visits.org_id')
    ->where('visits.id', $visitId)->where('organizations.name', 'like', 'Live Clinic %')
    ->first(['visits.id', 'visits.org_id', 'visits.visit_date', 'visits.created_by']);
if ($visit === null) {
    throw new RuntimeException('Turn fixtures require a visit of a live-test organization');
}
$token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
$db->table('visit_links')->insert(['id' => (string) Str::uuid(), 'org_id' => $visit->org_id, 'visit_id' => $visit->id,
    'token_hash' => hash('sha256', $token),
    'expires_at' => Carbon::parse($visit->visit_date, 'Africa/Cairo')->addDay()->setTime(6, 0)->toIso8601String(),
    'created_by' => $visit->created_by, 'created_at' => now()->toIso8601String()]);
echo $token;
