<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Auth;
use OGame\Models\User;
use Tests\IsolatedAccountTestCase;

/**
 * Test that user registration stores the current application locale in
 * users.lang, and that regional locale codes fit the language column.
 */
class RegisterLocaleTest extends IsolatedAccountTestCase
{
    /**
     * Registering while the app locale is a regional code (e.g. zh-TW) must
     * store the full code in users.lang instead of truncating it or defaulting
     * to English.
     */
    public function testRegistrationStoresRegionalLocale(): void
    {
        app()->setLocale('zh-TW');

        // The base test case acts as an existing user; registration needs a guest.
        Auth::logout();

        $email = 'locale-test-' . uniqid() . '@example.com';

        $this->post('/register', [
            'email' => $email,
            'password' => 'SuperSecret123',
        ])->assertStatus(302);

        $user = User::where('email', $email)->first();
        $this->assertNotNull($user, 'Registration should have created a user.');
        $this->assertSame('zh-TW', $user->lang, 'users.lang should store the full regional locale code.');
    }
}
