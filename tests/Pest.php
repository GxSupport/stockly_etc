<?php

use App\Services\DocumentOtpService;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Joriy foydalanuvchi nomidan aktni Telegram kodi bilan tasdiqlaydi (haqiqiy oqim: send-otp → confirm-code).
 */
function approveDocumentWithOtp(int $documentId): TestResponse
{
    test()->startSession();
    $otp = app(DocumentOtpService::class)->issue(
        $documentId,
        auth()->id(),
        DocumentOtpService::ACTION_CONFIRM
    );

    return test()->postJson(route('documents.confirm-code', $documentId), [
        'code' => $otp['code'],
        'token' => $otp['token'],
    ]);
}
