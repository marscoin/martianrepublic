<?php

use Tests\TestCase;

uses(TestCase::class)
    ->beforeEach(function () {
        $this->artisan('migrate:fresh', [
            '--path' => [
                'database/migrations/2025_01_26_202544_create_users_table.php',
                'database/migrations/2025_01_26_202544_create_profile_table.php',
                // Only include tables we actually need for auth
            ],
        ]);
    });

test('registration screen can be rendered', function () {
    $response = $this->get('/signup');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/signup', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect('/twofa');  // A new account sets up its authenticator first
});
