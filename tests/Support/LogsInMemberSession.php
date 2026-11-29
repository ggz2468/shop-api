<?php

namespace Tests\Support;

use App\Models\Member;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Hash;

trait LogsInMemberSession
{
    private function loginMemberSession(Member $member): array
    {
        config()->set('session.driver', 'array');
        config()->set('sanctum.stateful', ['localhost']);
        // Enable the real CSRF comparison; Laravel otherwise bypasses it while running PHPUnit.
        $this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $member->update(['password' => Hash::make('Password123')]);
        $this->withCredentials()->withHeader('Origin', 'http://localhost');
        $csrf = $this->get('/sanctum/csrf-cookie')->assertNoContent();
        $cookies = [
            config('session.cookie') => $csrf->getCookie(config('session.cookie'), false)->getValue(),
            'XSRF-TOKEN' => $csrf->getCookie('XSRF-TOKEN', false)->getValue(),
        ];
        $login = $this->withUnencryptedCookies($cookies)
            ->withHeader('X-XSRF-TOKEN', $cookies['XSRF-TOKEN'])
            ->postJson('/api/auth/login', [
                'email' => $member->email,
                'password' => 'Password123',
            ])->assertOk();
        $cookies = [
            config('session.cookie') => $login->getCookie(config('session.cookie'), false)->getValue(),
            'XSRF-TOKEN' => $login->getCookie('XSRF-TOKEN', false)->getValue(),
        ];
        $this->withUnencryptedCookies($cookies);
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-XSRF-TOKEN', $cookies['XSRF-TOKEN'])
            ->getJson('/api/auth/user')->assertOk();
        $this->assertAuthenticatedAs($member, 'web');
        $this->app['auth']->forgetGuards();

        return $cookies;
    }
}
