<?php

use App\Support\Migrations\FunctionDefinitionPatch;
use Illuminate\Database\Migrations\Migration;

/**
 * set_initial_owner_pin is the legacy first-owner path: before identity
 * enforcement, the clinic's first device chooses the owner's PIN. An
 * enforced clinic's owner chooses a PIN only through owner setup
 * (auth_set_first_owner_account, which already requires enforcement), and
 * the web client never offers the legacy screen there (App.tsx). The legacy
 * function now refuses enforced clinics with the same `unavailable` (404)
 * as its other checks; clinics that are not enforced keep it unchanged.
 */
return new class extends Migration
{
    private const BEFORE = "IF v_member.id IS NULL OR v_member.role <> 'owner' OR NOT v_member.is_active THEN";

    private const AFTER = "IF v_member.id IS NULL OR v_member.role <> 'owner' OR NOT v_member.is_active
            OR EXISTS (SELECT 1 FROM organizations WHERE id=v_org AND identity_enforced_at IS NOT NULL) THEN";

    public function up(): void
    {
        FunctionDefinitionPatch::run('public.set_initial_owner_pin(jsonb)', [self::BEFORE => self::AFTER]);
    }

    public function down(): void
    {
        FunctionDefinitionPatch::run('public.set_initial_owner_pin(jsonb)', [self::AFTER => self::BEFORE]);
    }
};
