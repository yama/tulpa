<?php

namespace App\Actions;

use App\Enums\RegistrationRefusal;
use App\Exceptions\EngineerLeadNotSavedException;
use App\Exceptions\RegistrationRefusedException;
use App\Models\EngineerLead;
use App\Services\EngineerRegistrationSettings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * 登録フォームから入った人を、見込みエンジニアとして保存する（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。
 *
 * - 同じメールアドレスの登録があるかは調べない（応答から登録の有無を分からせない）。毎回、新しい1件にする
 * - 件数の上限は2つ。同じ IP アドレスから1時間に ADDRESS_LIMIT 件（回数の制限で数え、見込みに IP アドレスを残さない）と、
 *   全体で直近の24時間に DAILY_LIMIT 件（保存されている見込みで数えるので、消せば受付が戻る）
 * - 上限の確認から保存までは、全体で1件ずつ行う。同時に送られると、どれも保存の前の件数を見て上限を超えるため
 * - 同意の日時と、そのとき示した文は、送られた値でなくここで決める
 */
final class RegisterEngineerLead
{
    public const ADDRESS_LIMIT = 10;

    private const ADDRESS_DECAY_SECONDS = 3600;

    public const DAILY_LIMIT = 50;

    private const MUTEX = 'engineer-registration|mutex';

    /** 順番を待つ上限。待つあいだワーカーを占めるので短くする */
    private const MUTEX_WAIT_SECONDS = 3;

    /** 処理が途中で落ちたときに、排他が自然に外れるまで */
    private const MUTEX_TTL_SECONDS = 30;

    public function __construct(private readonly EngineerRegistrationSettings $settings) {}

    /**
     * @param  array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}  $content
     *
     * @throws RegistrationRefusedException 件数の上限か混雑で受け付けない
     * @throws EngineerLeadNotSavedException
     */
    public function handle(array $content, #[SensitiveParameter] string $ip): void
    {
        try {
            Cache::lock(self::MUTEX, self::MUTEX_TTL_SECONDS)
                ->block(self::MUTEX_WAIT_SECONDS, fn () => $this->register($content, $ip));
        } catch (LockTimeoutException) {
            throw new RegistrationRefusedException(RegistrationRefusal::Busy);
        }
    }

    /**
     * 直近の24時間の登録が、全体の上限に達しているか（ダッシュボードにも出す）
     */
    public static function hasReachedDailyLimit(): bool
    {
        return EngineerLead::query()->where('created_at', '>', now()->subDay())->count() >= self::DAILY_LIMIT;
    }

    /**
     * 上限の確認と保存。handle() の排他の中で呼ぶ
     *
     * @param  array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}  $content
     */
    private function register(array $content, #[SensitiveParameter] string $ip): void
    {
        // RateLimiter はキーの記号を変換して縮めるので、英数字だけのハッシュにして渡す（LoginRequest::throttleKey() と同じ）
        $addressKey = 'engineer-registration|'.hash('sha256', $ip);
        if (RateLimiter::tooManyAttempts($addressKey, self::ADDRESS_LIMIT)) {
            throw new RegistrationRefusedException(RegistrationRefusal::AddressLimit);
        }

        if (self::hasReachedDailyLimit()) {
            throw new RegistrationRefusedException(RegistrationRefusal::DailyLimit);
        }

        $lead = new EngineerLead($content);
        $lead->consented_at = now();
        $lead->consent_text = $this->settings->purposeText();

        // 回数を数えられなければ保存も取り消す（保存したのにエラーの画面を出すと、送り直しで2件になる）
        DB::transaction(function () use ($lead, $addressKey): void {
            try {
                $lead->save();
            } catch (QueryException $exception) {
                throw EngineerLeadNotSavedException::from($exception);
            }
            RateLimiter::hit($addressKey, self::ADDRESS_DECAY_SECONDS);
        });
    }
}
