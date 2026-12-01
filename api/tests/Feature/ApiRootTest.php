<?php

test('the API root and unknown paths answer with the same JSON 404 without framework details', function () {
    foreach (['/', '/this-route-does-not-exist'] as $path) {
        $response = $this->get($path);

        $response->assertStatus(404)->assertExactJson([
            'error' => 'not_found',
            'message' => 'لم يتم العثور على المورد',
        ]);
        expect($response->headers->get('content-type'))->toContain('application/json');
        expect(strtolower($response->getContent()))->not->toContain('laravel');
        expect(strtolower(json_encode($response->headers->all(), JSON_THROW_ON_ERROR)))->not->toContain('laravel');
    }
});
