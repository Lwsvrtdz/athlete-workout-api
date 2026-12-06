<?php

test('the sample api returns a json response', function () {
    $this->getJson('/api/sample')
        ->assertOk()
        ->assertExactJson([
            'message' => 'Hello from the athlete API',
            'status' => 'ok',
        ]);
});
