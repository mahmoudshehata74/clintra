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

test('an empty or whitespace-only anchor is refused instead of inserting text anywhere', function (string $anchor) {
    FunctionDefinitionPatch::apply('public.f(jsonb)', 'BEGIN  x := 1;  END', [$anchor => 'y := 2;']);
})->with(['empty' => [''], 'spaces' => ['   '], 'newline' => ["\n"]])
    ->throws(RuntimeException::class, 'public.f(jsonb): an anchor must contain text, not only whitespace.');

test('several anchors in one call are each replaced once, in order', function () {
    expect(FunctionDefinitionPatch::apply('public.f(jsonb)', "BEGIN\n a := 1;\n b := 2;\nEND", ['a := 1;' => 'a := 3;', 'b := 2;' => 'b := 4;']))
        ->toBe("BEGIN\n a := 3;\n b := 4;\nEND");
});

test('regular expression characters in an anchor are matched literally', function () {
    $definition = "IF p->>'otp' ~ '^[0-9]{6}$' AND (x).y = ANY(\$1) THEN";

    expect(FunctionDefinitionPatch::apply('public.f(jsonb)', $definition, ["'^[0-9]{6}$'" => "'^[0-9]{8}$'", '(x).y = ANY($1)' => 'true']))
        ->toBe("IF p->>'otp' ~ '^[0-9]{8}$' AND true THEN");
    expect(fn () => FunctionDefinitionPatch::apply('public.f(jsonb)', $definition, ['[0-9]{7}' => 'z']))
        ->toThrow(RuntimeException::class, 'found 0 times');
});
