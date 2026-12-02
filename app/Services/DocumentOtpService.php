<?php

namespace App\Services;

/**
 * Akt bo'yicha amalni (tasdiqlash yoki rad etish) Telegram kodi bilan tasdiqlash.
 *
 * Kod sessiyada ochiq saqlanmaydi (faqat HMAC), aniq akt, foydalanuvchi va amalga bog'lanadi,
 * muddati va urinishlar soni cheklangan, bir marta ishlatiladi.
 */
class DocumentOtpService
{
    public const ACTION_CONFIRM = 'confirm';

    public const ACTION_REJECT = 'cancel';

    public const TTL_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    private const SESSION_KEY = 'document_otp';

    /**
     * Yangi kod yaratadi; oldingi kod bekor bo'ladi.
     *
     * @return array{token: string, code: string}
     */
    public function issue(int $documentId, int $userId, string $action): array
    {
        $token = bin2hex(random_bytes(16));
        $code = (string) random_int(100000, 999999);

        session([self::SESSION_KEY => [
            'token' => $token,
            'code_hash' => $this->hash($code),
            'document_id' => $documentId,
            'user_id' => $userId,
            'action' => $action,
            'expires_at' => now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
            'attempts' => 0,
        ]]);

        return ['token' => $token, 'code' => $code];
    }

    /**
     * Kodni tekshiradi; to'g'ri bo'lsa kod o'chiriladi.
     *
     * @throws \Exception
     */
    public function verify(int $documentId, int $userId, string $action, string $token, string $code): void
    {
        $otp = session(self::SESSION_KEY);

        if (! is_array($otp)
            || $otp['document_id'] !== $documentId
            || $otp['user_id'] !== $userId
            || $otp['action'] !== $action
            || ! hash_equals($otp['token'], $token)) {
            throw new \Exception('Неверный код подтверждения');
        }

        if ($otp['expires_at'] < now()->getTimestamp()) {
            $this->forget();

            throw new \Exception('Срок действия кода истёк. Запросите новый код.');
        }

        if ($otp['attempts'] >= self::MAX_ATTEMPTS) {
            $this->forget();

            throw new \Exception('Превышено число попыток. Запросите новый код.');
        }

        if (! hash_equals($otp['code_hash'], $this->hash($code))) {
            $otp['attempts']++;
            session([self::SESSION_KEY => $otp]);

            throw new \Exception('Неверный код подтверждения');
        }

        $this->forget();
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    private function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
