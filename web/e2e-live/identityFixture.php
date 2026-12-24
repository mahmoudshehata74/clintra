<?php

use App\Support\Identity\Password;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../api/vendor/autoload.php';
$app = require __DIR__.'/../../api/bootstrap/app.php';
// A refusal (the testing-database guard while booting, or this script's own
// checks below) must exit non-zero: the framework's handler would print it
// and exit 0, and the caller would carry on as if the fixtures had run.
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
    throw new RuntimeException('Identity fixtures require clintra_test');
}

[, $action, $org] = $argv;
$organization = $db->table('organizations')->where('id', $org)->where('name', 'like', 'Live Clinic %');
if (! $organization->exists()) {
    throw new RuntimeException('Identity fixtures require a live-test organization');
}

$db->transaction(function () use ($db, $organization, $action, $org) {
    if ($action === 'enforce') {
        $organization->update(['identity_enforced_at' => now()->toIso8601String()]);
        return;
    }
    if ($action === 'deactivate') {
        $db->table('memberships')->where('org_id', $org)->where('username', 'live-assistant')->update(['is_active' => false]);
        return;
    }
    if ($action !== 'prepare' && $action !== 'prepare-rollout') {
        throw new RuntimeException('Unknown identity fixture action');
    }

    $owner = $db->table('memberships')->where('org_id', $org)->where('role', 'owner')->first();
    $assistant = (string) Str::uuid();
    $user = (string) Str::uuid();
    $db->table('users')->insert([
        'id' => $user, 'org_id' => $org, 'full_name' => 'Live Identity Assistant', 'phone' => '+2011'.random_int(10000000, 99999999), 'is_active' => true,
    ]);
    $db->table('memberships')->insert([
        'id' => $assistant, 'user_id' => $user, 'org_id' => $org, 'role' => 'assistant', 'is_active' => true,
        'location_scope' => 'all', 'practitioner_scope' => 'all', 'username' => 'live-assistant',
        'permissions' => $action === 'prepare-rollout' ? '{messages.send}' : '{}',
        'pin_hash' => $owner->pin_hash, 'pin_salt' => $owner->pin_salt,
    ]);
    if ($action === 'prepare') {
        $db->table('memberships')->where('id', $owner->id)->update(['username' => 'live-owner']);
    }
    foreach ($action === 'prepare' ? [$owner->id, $assistant] : [$assistant] as $member) {
        $db->table('member_passwords')->insert([
            'membership_id' => $member, 'org_id' => $org, 'password_hash' => Password::hash('Password for this live fixture'),
            'must_change' => false, 'set_at' => now()->toIso8601String(),
        ]);
    }
});
