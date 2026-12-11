<?php

namespace App\Services;

use App\Notifications\EmailVerificationLinkNotification;
use App\Repositories\MemberRepository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class VerificationService
{
    public function __construct(
        private MemberRepository $memberRepository,
        private CacheRepository $cache,
        private ConfigRepository $config,
        private LoggerInterface $logger,
    ) {}

    /**
     * 發送電子郵件驗證連結
     *
     * @return array{status: int, message: string}
     */
    public function sendEmailVerificationLink(string $email): array
    {
        // 透過電子郵件取得會員資料
        $member = $this->memberRepository->first(['email', $email]);

        // 檢查對應會員資料是否存在，若不存在則直接回傳發送成功的訊息，以避免洩漏會員資料的存在與否給潛在攻擊者。
        if ($member === null) {
            $this->logger->warning('嘗試發送電子郵件驗證連結，但找不到對應的會員資料', ['email' => $email]);

            return [
                'status' => 200,
                'message' => '電子郵件驗證連結發送成功。',
            ];
        }

        // 透過會員編號取得已發送的驗證 token，並刪除舊的 token 快取資料，確保每次發送驗證連結時只有一個有效的 token 留在快取中。
        $cacheKey = "email_verify:member:{$member->id}";
        $existingTokenHash = $this->cache->pull($cacheKey);
        if ($existingTokenHash !== null) {
            $this->cache->forget("email_verify:token:$existingTokenHash");
        }

        // 重新產生驗證 token
        $verificationToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $verificationTokenHash = hash('sha256', $verificationToken);

        try {
            // 將 token 與會員編號的對應關係快取起來，設定過期時間為 10 分鐘。
            $expiresAt = now()->addMinutes(10);
            $storedTokenIndex = $this->cache->put("email_verify:token:$verificationTokenHash", $member->id, $expiresAt);
            $storedMemberIndex = $this->cache->put($cacheKey, $verificationTokenHash, $expiresAt);
            if (! $storedTokenIndex || ! $storedMemberIndex) {
                throw new RuntimeException('電子郵件驗證 token 儲存失敗。');
            }

            $frontendUrl = $this->config->get('services.frontend_url');
            if (empty($frontendUrl)) {
                throw new RuntimeException('前端 URL 未設定，請確認服務設定。');
            }

            // 發送電子郵件驗證連結通知信
            $frontendUrl = rtrim($frontendUrl, '/');
            $verificationUrl = sprintf('%s/verifications/email/verify?token=%s', $frontendUrl, $verificationToken);
            $member->notify(new EmailVerificationLinkNotification($verificationUrl));
        } catch (Throwable $e) {
            // 因發送電子郵件驗證連結通知信失敗，故刪除剛剛建立的 token 快取資料，以避免無效的 token 留在快取中。
            $this->cache->forget("email_verify:token:$verificationTokenHash");
            $this->cache->forget($cacheKey);

            // 捕捉發送通知過程中可能發生的例外，並將錯誤訊息紀錄於 Log 中，最後回傳發送失敗的訊息。
            $this->logger->error('電子郵件驗證連結發送失敗', ['exception' => $e]);

            return [
                'status' => 500,
                'message' => '電子郵件驗證連結發送失敗，請稍後再試。',
            ];
        }

        return [
            'status' => 200,
            'message' => '電子郵件驗證連結發送成功。',
        ];
    }

    /**
     * 驗證電子郵件
     *
     * @return array{status: int, message: string}
     */
    public function verifyEmail(string $token): array
    {
        $hashedTokenCacheKey = 'email_verify:token:'.hash('sha256', $token);
        $data = $this->cache->pull($hashedTokenCacheKey);

        if ($data === null) {
            return [
                'status' => 422,
                'message' => '驗證連結無效或已過期。',
            ];
        }

        // 取得會員編號
        if (is_array($data)) {
            $memberId = $data['member_id'] ?? null;
        } else {
            $memberId = $data;
        }

        // 判斷會員編號是否為數值
        if (! is_numeric($memberId)) {
            return [
                'status' => 422,
                'message' => '驗證連結無效或已過期。',
            ];
        }

        $memberId = (int) $memberId;

        $member = $this->memberRepository->first(['id', $memberId]);

        // 確認資料庫中是否存在對應會員資料，若不存在則直接刪除 token 快取並回傳驗證失敗。
        if ($member === null) {
            $this->cache->forget("email_verify:member:$memberId");

            return [
                'status' => 500,
                'message' => '驗證失敗，無法找到對應的會員資料。',
            ];
        }

        // 確認會員是否已完成驗證，若已驗證則直接刪除 token 快取並回傳驗證成功。
        if ($member->email_verified_at !== null) {
            $this->cache->forget("email_verify:member:$memberId");

            return [
                'status' => 200,
                'message' => '電子郵件已完成驗證。',
            ];
        }

        try {
            // 將會員的電子郵件驗證時間更新為目前時間
            $affectedRowCounts = $this->memberRepository->update(['id', $memberId], [
                'email_verified_at' => now(),
            ]);

            if ($affectedRowCounts === 0) {
                throw new RuntimeException('電子郵件驗證失敗：驗證狀態未更新');
            }
        } catch (Throwable $e) {
            $this->logger->error('電子郵件驗證失敗：更新驗證狀態時發生例外', [
                'member_id' => $memberId,
                'exception' => $e,
            ]);

            return [
                'status' => 500,
                'message' => '驗證失敗，請稍後再試。',
            ];
        }

        // 刪除 token 與 member 索引 key。
        $this->cache->forget("email_verify:member:$memberId");

        return [
            'status' => 200,
            'message' => '電子郵件驗證成功。',
        ];
    }
}
