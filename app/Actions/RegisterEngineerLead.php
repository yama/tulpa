<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailType;
use App\Enums\RegistrationRefusal;
use App\Exceptions\EngineerLeadFileNotStoredException;
use App\Exceptions\EngineerLeadNotSavedException;
use App\Exceptions\RegistrationRefusedException;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Services\DemoMode;
use App\Services\EngineerRegistrationSettings;
use App\Services\RegistrationAcknowledgementLimit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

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
 * - 添えられたファイル（ExecPlan 031 U2。同「6.13」、hosting-and-operations-constraints.md「3.3」）は、ロックを取る前に置き、断るか失敗したら
 *   ロックを外した後に消す。ロックの中は DB の読み書きだけにし、待たせる時間がファイルの大きさで変わらないようにする。上限は置く前にも見て、
 *   ロックの中で数え直す
 * - 同意の日時と、そのとき示した文は、送られた値でなくここで決める
 * - 新規登録の通知と受付完了メールの「送信前」の記録を、見込みと同じトランザクションで残す（ExecPlan 033。同「6.15」）。送るのは、応答を返した後
 *   （SendRegistrationNotice・SendRegistrationAcknowledgement）
 * - 受付完了メールの回数は、確定した後、ロックを外す前に数える（RegistrationAcknowledgementLimit）。確定の前に数えると、保存できなかった登録も
 *   数える。ロックの外で数えると、同時の登録で数え落とす
 * - ロックの中で、デモ中かを見直す（ExecPlan 040 U2。同「6.21」）。デモを始める処理（StartDemo）も同じロックを持つので、順番を待つ間にデモが始まった
 *   送信は保存しない。画面を開く前の確認（EngineerRegistrationGuard）と同じ 404 にする
 */
final class RegisterEngineerLead
{
    public const ADDRESS_LIMIT = 10;

    private const ADDRESS_DECAY_SECONDS = 3600;

    public const DAILY_LIMIT = 50;

    /** 順番を待つ上限。待つあいだワーカーと DB の接続を占めるので短くする */
    private const MUTEX_WAIT_SECONDS = 3;

    public function __construct(private readonly EngineerRegistrationSettings $settings, private readonly RegistrationAcknowledgementLimit $acknowledgementLimit, private readonly DemoMode $demo) {}

    /**
     * トランザクションの外から呼ぶ。中から呼ぶと、保存が確定する前にロックが外れ、上限を超えうる
     *
     * @param  array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}  $content
     * @param  EngineerLeadUpload|null  $upload  添えられたファイル（無ければ null）
     *
     * @throws RegistrationRefusedException 件数の上限・混雑・ファイルの合計の上限で受け付けない
     * @throws EngineerLeadFileNotStoredException ファイルを保存できなかった
     * @throws EngineerLeadNotSavedException
     * @throws NotFoundHttpException デモの間
     */
    public function handle(array $content, #[SensitiveParameter] string $ip, ?EngineerLeadUpload $upload = null): RegisteredLeadMails
    {
        // RateLimiter はキーの記号を変換して縮めるので、英数字だけのハッシュにして渡す（LoginRequest::throttleKey() と同じ）
        $addressKey = 'engineer-registration|'.hash('sha256', $ip);
        // ロックの外なので、1時間を過ぎていると回数を消す tooManyAttempts() は使わない。それでも file のキャッシュは、期限の切れたキーを読むと
        // 消すので、同時に数えられた分が消え、同じ IP の上限を少し超えることはある（open-questions.md「2.14」）
        if (RateLimiter::attempts($addressKey) >= self::ADDRESS_LIMIT && RateLimiter::availableIn($addressKey) > 0) {
            throw new RegistrationRefusedException(RegistrationRefusal::AddressLimit);
        }

        if ($upload === null) {
            return $this->registerInTurn($content, $addressKey);
        }

        self::ensureRoom(hasFile: true);
        $stored = $upload->store();
        $isWritten = false;
        try {
            return $this->registerInTurn($content, $addressKey, $stored, $isWritten);
        } catch (Throwable $exception) {
            if ($isWritten) {
                // 確定（COMMIT）の所で失敗した。DB の側では確定していることがあるので消さず、場所だけを残す
                Log::error('登録の確定に失敗した。このファイルを指す行が無ければ、ファイルは消してよい', ['path' => $stored->path]);
            } else {
                EngineerLeadUpload::discard($stored);
            }

            throw $exception;
        }
    }

    /**
     * 順番を待ち、ロックとトランザクションの中で register() を行う。戻るか例外を投げたとき、ロックは外れている
     *
     * @param  array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}  $content
     * @param  EngineerLeadFile|null  $stored  置いたファイル（無ければ null）
     * @param  bool  $isWritten  戻す値。行を書き終えて、確定へ進んだか。true なのに例外になったら、確定したかは分からない。置いたファイルを消してよいかを
     *                           決めるためのもので、ファイルが無ければ要らない
     */
    private function registerInTurn(array $content, #[SensitiveParameter] string $addressKey, ?EngineerLeadFile $stored = null, bool &$isWritten = false): RegisteredLeadMails
    {
        $isLocked = false;
        try {
            [$notice, $acknowledgement] = DB::transaction(function () use ($content, $addressKey, $stored, &$isLocked, &$isWritten): array {
                // 数を文字列で返す DB の構成もある
                $isLocked = in_array(DB::scalar('select get_lock(?, ?)', [self::mutexName(), self::MUTEX_WAIT_SECONDS]), [1, '1'], true);
                if (! $isLocked) {
                    throw new RegistrationRefusedException(RegistrationRefusal::Busy);
                }
                $mails = $this->register($content, $addressKey, $stored);
                $isWritten = true;

                return $mails;
            });

            return new RegisteredLeadMails($notice, $acknowledgement, $this->acknowledgementLimit->count($content['email']));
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
     * 添えられたファイルの合計が上限に達しているか。残りが1つの上限（5MB）を切ったら、送られた大きさによらず受けない
     */
    public static function hasReachedFileTotalLimit(): bool
    {
        // 合計は、DB の種類によって文字列で返る
        return (int) EngineerLeadFile::query()->sum('size') > (EngineerLeadFile::TOTAL_MAX_KILOBYTES - EngineerLeadFile::MAX_KILOBYTES) * 1024;
    }

    /**
     * 全体の件数と、ファイルがあればその合計が、上限に達していないことを確かめる
     *
     * @throws RegistrationRefusedException
     */
    private static function ensureRoom(bool $hasFile): void
    {
        if (self::hasReachedDailyLimit()) {
            throw new RegistrationRefusedException(RegistrationRefusal::DailyLimit);
        }

        if ($hasFile && self::hasReachedFileTotalLimit()) {
            throw new RegistrationRefusedException(RegistrationRefusal::FileTotalLimit);
        }
    }

    /**
     * 上限の確認と保存。registerInTurn() のロックとトランザクションの中で呼ぶ
     *
     * @param  array{name: string, email: string, residence: ?string, years_of_experience: ?int, skills: string, desired_work_style: ?string, profile_text: ?string}  $content
     * @return array{EngineerLeadMail, EngineerLeadMail} 新規登録の通知と、受付完了メールの「送信前」の記録
     */
    private function register(array $content, #[SensitiveParameter] string $addressKey, ?EngineerLeadFile $stored): array
    {
        if ($this->demo->isActive()) {
            throw new NotFoundHttpException;
        }

        if (RateLimiter::tooManyAttempts($addressKey, self::ADDRESS_LIMIT)) {
            throw new RegistrationRefusedException(RegistrationRefusal::AddressLimit);
        }

        self::ensureRoom(hasFile: $stored !== null);

        $lead = new EngineerLead($content);
        $lead->consented_at = now();
        $lead->consent_text = $this->settings->purposeText();

        try {
            $lead->save();
            $stored?->engineerLead()->associate($lead)->save();
            $mails = [
                EngineerLeadMail::recordPending($lead, EngineerLeadMailType::RegistrationNotice),
                EngineerLeadMail::recordPending($lead, EngineerLeadMailType::RegistrationAcknowledgement),
            ];
        } catch (QueryException $exception) {
            throw EngineerLeadNotSavedException::from($exception);
        }
        // 数えられなければ、例外で保存も取り消す（保存したのにエラーの画面を出すと、送り直しで2件になる）
        RateLimiter::hit($addressKey, self::ADDRESS_DECAY_SECONDS);

        return $mails;
    }
}
