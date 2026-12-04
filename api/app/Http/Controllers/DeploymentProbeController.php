<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DeploymentProbeController
{
    public function health()
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true);

        return response()->json([
            'status' => 'ok',
            'time' => now('UTC')->toIso8601String(),
            'version' => $composer['version'] ?? 'unknown',
        ]);
    }

    public function user(Request $request)
    {
        return $request->user();
    }

    public function isolationProbe()
    {
        $seen = DB::selectOne("SELECT current_setting('app.membership_id', true) AS membership_id");
        $visibleOrgIds = DB::table('organizations')->pluck('id');

        return response()->json([
            'membership_id' => $seen->membership_id,
            'visible_organization_ids' => $visibleOrgIds,
        ]);
    }
}
