<?php

test('the application returns a successful response', function () {
    $this->getJson('/')
        ->assertOk()
        ->assertJson([
            'name' => config('app.name'),
            'status' => 'ok',
        ]);
});
