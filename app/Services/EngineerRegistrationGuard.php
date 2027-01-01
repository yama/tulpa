<?php

namespace App\Services;

use App\Enums\RegistrationRefusal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 登録フォームの入口の番（ExecPlan 028 U2）。閉じているときの 404 と、断った理由の警告のログ
 */
final class EngineerRegistrationGuard
{
    /** 同じ理由の警告を残す間隔（秒） */
    private const WARNING_INTERVAL_SECONDS = 3600;

    public function __construct(private readonly EngineerRegistrationSettings $settings, private readonly DemoMode $demo) {}

    /**
     * 開いていなければ 404 にする。デモの間は、開ける設定でも閉じる（ExecPlan 040 U2。警告には残さない）。導入者が開けるつもりの設定（切り替えが閉じていない）なら、足りない所を警告に残す
     *
     * @throws NotFoundHttpException
     */
    public function ensureOpen(): void
    {
        if ($this->settings->isOpen()) {
            if ($this->demo->isActive()) {
                throw new NotFoundHttpException;
            }

            return;
        }

        $problems = $this->settings->problems();
        if ($problems !== []) {
            $this->warn(RegistrationRefusal::Misconfigured, ['problems' => $problems]);
        }

        throw new NotFoundHttpException;
    }

    /**
     * 断った理由を警告に残す。続けて送られてもログがあふれないよう、同じ理由は間隔を空ける。送られた値と IP アドレスは渡さない
     *
     * @param  array<string, list<string>>  $context
     */
    public function warn(RegistrationRefusal $reason, array $context = []): void
    {
        if (Cache::add('engineer-registration|warned|'.$reason->value, true, self::WARNING_INTERVAL_SECONDS)) {
            Log::warning($reason->logMessage(), $context);
        }
    }
}
