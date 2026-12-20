<?php

use App\Support\Migrations\FunctionDefinitionPatch;

/**
 * Migrations that change a function by replacing text in its definition
 * (pg_get_functiondef) must find each anchor exactly once, whatever line
 * endings or indentation the stored body carries, and must say clearly what
 * did not match when the database holds an older body.
 */
test('an anchor matches across differences in line endings and indentation', function () {
    $definition = "BEGIN\r\n    SELECT id\r\n      INTO v_id FROM users;\r\n    RETURN v_id;\r\nEND";

    $patched = FunctionDefinitionPatch::apply('public.f(jsonb)', $definition, [
        "SELECT id\n INTO v_id FROM users;" => 'SELECT id INTO v_id FROM users WHERE org_id = v_org;',
    ]);

    expect($patched)->toBe("BEGIN\r\n    SELECT id INTO v_id FROM users WHERE org_id = v_org;\r\n    RETURN v_id;\r\nEND");
});

test('the body is left byte for byte as it was outside the replaced text', function () {
    $definition = "BEGIN\n  x := 1;\n  y := 2;\nEND";

    expect(FunctionDefinitionPatch::apply('public.f(jsonb)', $definition, ['x := 1;' => 'x := 3;']))
        ->toBe("BEGIN\n  x := 3;\n  y := 2;\nEND");
});

test('whitespace around an anchor does not swallow the neighbouring lines\' indentation', function () {
    $definition = "BEGIN\n\n    x := 1;\n    y := 2;\nEND";

    expect(FunctionDefinitionPatch::apply('public.f(jsonb)', $definition, ["        x := 1;\n" => "        x := 3;\n"]))
        ->toBe("BEGIN\n\n    x := 3;\n    y := 2;\nEND");
});

test('replacement text is inserted literally', function () {
    $patched = FunctionDefinitionPatch::apply('public.f(jsonb)', 'BEGIN x := 1; END', ['x := 1;' => 'x := $1 || \'\\1\';']);

    expect($patched)->toBe('BEGIN x := $1 || \'\\1\'; END');
});

test('a missing anchor fails naming the function and the anchor', function () {
    FunctionDefinitionPatch::apply('public.provision_organization(jsonb)', "BEGIN\n x := 1;\nEND", [
        "y := 2;\n z := 3;" => 'y := 4;',
    ]);
})->throws(RuntimeException::class, 'public.provision_organization(jsonb): expected text found 0 times, not once: "y := 2;"');

test('an anchor found twice fails', function () {
    FunctionDefinitionPatch::apply('public.f(jsonb)', 'x := 1; x := 1;', ['x := 1;' => 'x := 2;']);
})->throws(RuntimeException::class, 'public.f(jsonb): expected text found 2 times, not once');

test('whitespace is not invented where the anchor has none', function () {
    FunctionDefinitionPatch::apply('public.f(jsonb)', 'a := b ;', ['a := b;' => 'a := c;']);
})->throws(RuntimeException::class, 'found 0 times');
