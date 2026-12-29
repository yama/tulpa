<?php

namespace App\Actions;

use App\Enums\RegistrationRefusal;
use App\Exceptions\EngineerLeadNotSavedException;
use App\Exceptions\RegistrationRefusedException;
use App\Models\EngineerLead;
use App\Services\EngineerRegistrationSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;

/**
 * 登録フォームから入った人を、見込みエンジニアとして保存する（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。
 *
 * - 同じメールアドレスの登録があるかは調べない（応答から登録の有無を分からせない）。毎回、新しい1件にする
 * - 件数の上限は2つ。同じ IP アドレスから1時間に ADDRESS_LIMIT 件（回数の制限で数え、見込みに IP アドレスを残さない）と、
 *   全体で直近の24時間に DAILY_LIMIT 件（保存されている見込みで数えるので、消せば受付が戻る）
 * - 上限の確認から保存の確定までは、DB の名前付きロック（GET_LOCK）で全体で1件ずつ行う。同時に送られると、どれも保存の前の件数を
 *   見て上限を超えるため。このロックには期限が無く、処理が長く止まっても外れない。処理が落ちて接続が切れれば外れる
 * - ロックはトランザクションの中で取る。途中で接続が切れたとき、Laravel が黙ってつなぎ直し、ロックの無いまま保存するのを防ぐ
 * - 同じ IP アドレスの上限は、順番を待つ前にも見る。上限に達した送信が待ち続けて、ほかの人を「混雑」にしないため
 * - 同意の日時と、そのとき示した文は、送られた値でなくここで決める
 */
final class RegisterEngineerLead
{
    public const ADDRESS_LIMIT = 10;

    private const ADDRESS_DECAY_SECONDS = 3600;

    public const DAILY_LIMIT = 50;

    /** 順番を待つ上限。待つあいだワーカーと DB の接続を占めるので短くする */
    private const MUTEX_WAIT_SECONDS = 3;

    public function __construct(private readonly EngineerRegistrationSettings $settings) {}

    /**
     * トランザクションの外から呼ぶ。中から呼ぶと、保存が確定する前にロックが外れ、上限を超えうる
     *
     * @param  array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}  $content
     *
     * @throws RegistrationRefusedException 件数の上限か混雑で受け付けない
     * @throws EngineerLeadNotSavedException
     */
    public function handle(array $content, #[SensitiveParameter] string $ip): void
    {
        // RateLimiter はキーの記号を変換して縮めるので、英数字だけのハッシュにして渡す（LoginRequest::throttleKey() と同じ）
        $addressKey = 'engineer-registration|'.hash('sha256', $ip);
        // ロックの外なので、1時間を過ぎていると回数を消す tooManyAttempts() は使わない。それでも file のキャッシュは、期限の切れたキーを読むと
        // 消すので、同時に数えられた分が消え、同じ IP の上限を少し超えることはある（open-questions.md「2.14」）
        if (RateLimiter::attempts($addressKey) >= self::ADDRESS_LIMIT && RateLimiter::availableIn($addressKey) > 0) {
            throw new RegistrationRefusedException(RegistrationRefusal::AddressLimit);
        }

        $isLocked = false;
        try {
            DB::transaction(function () use ($content, $addressKey, &$isLocked): void {
                // 数を文字列で返す DB の構成もある
                $isLocked = in_array(DB::scalar('select get_lock(?, ?)', [self::mutexName(), self::MUTEX_WAIT_SECONDS]), [1, '1'], true);
                if (! $isLocked) {
                    throw new RegistrationRefusedException(RegistrationRefusal::Busy);
                }
                $this->register($content, $addressKey);
            });
        } finally {
            if ($isLocked) {
                // 外せないのは接続が切れたときで、ロックも残らない。保存した後にエラーの画面を出すと、送り直しで2件になるので、記録だけする
                rescue(fn () => DB::scalar('select release_lock(?)', [self::mutexName()], useReadPdo: false));
            }
        }
    }

    /**
     * ロックの名前。DB のサーバー全体で共通なので、1つのサーバーにある別の Tulpa と重ならないように、DB の名前を混ぜる（64文字まで）
     */
    public static function mutexName(): string
    {
        return 'engineer-registration|'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 40);
    }

    /**
     * 直近の24時間の登録が、全体の上限に達しているか（ダッシュボードにも出す）
     */
    public static function hasReachedDailyLimit(): bool
    {
        return EngineerLead::query()->where('created_at', '>', now()->subDay())->count() >= self::DAILY_LIMIT;
    }

    /**
     * 上限の確認と保存。handle() のロックとトランザクションの中で呼ぶ
     *
     * @param  array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}  $content
     */
    private function register(array $content, #[SensitiveParameter] string $addressKey): void
    {
        if (RateLimiter::tooManyAttempts($addressKey, self::ADDRESS_LIMIT)) {
            throw new RegistrationRefusedException(RegistrationRefusal::AddressLimit);
        }

        if (self::hasReachedDailyLimit()) {
            throw new RegistrationRefusedException(RegistrationRefusal::DailyLimit);
        }

        $lead = new EngineerLead($content);
        $lead->consented_at = now();
        $lead->consent_text = $this->settings->purposeText();

        try {
            $lead->save();
        } catch (QueryException $exception) {
            throw EngineerLeadNotSavedException::from($exception);
        }
        // 数えられなければ、例外で保存も取り消す（保存したのにエラーの画面を出すと、送り直しで2件になる）
        RateLimiter::hit($addressKey, self::ADDRESS_DECAY_SECONDS);
    }
}
