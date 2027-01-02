<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Mail\FailureNoticeMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Throwable;

/**
 * 控えたエラーを、オーナーか、導入者が決めた宛先へメールで知らせる（ExecPlan 041 U2。access-control-and-roles.md「6.22」、open-questions.md「2.29」）。
 * 送ってよい設定かは MailSettings、送る直前の守りは OutboundMailer が見る。ここでは作らない
 */
final class FailureNoticeSender
{
    /** 同じ障害を、もう一度知らせるまでの秒数。全体の上限も、この間の数で見る */
    public const INTERVAL_SECONDS = 3600;

    public const MAX_PER_INTERVAL = 5;

    /** 中身は「障害を見分ける値 => 知らせた時刻」。1つにまとめ、読み書きを1回ずつにする */
    public const CACHE_KEY = 'failure-notices';

    public function __construct(
        private readonly Application $app,
        private readonly CacheFactory $cache,
        private readonly FailureNoticeAddress $address,
        private readonly MailSettings $mail,
    ) {}

    /**
     * @param  list<FailureDetails>  $failures
     */
    public function send(array $failures): void
    {
        // 送れない間（デモの間など）は数えない。送れるようになったら、同じ障害でもすぐに届く
        if (! $this->app->environment('production') || $this->address->isOff() || ! $this->mail->isSendable()) {
            return;
        }
        // 送る前に数える。送信サーバーが応答しないときに、要求のたびに待たない
        $allowed = $this->countAllowed($failures);
        if ($allowed === []) {
            return;
        }

        $isMalformed = $this->address->isMalformed();
        if ($isMalformed) {
            rescue(fn () => Log::warning(FailureNoticeAddress::ENV.' の形が違うので、エラーの知らせをオーナーへ送る'), report: false);
        }
        $recipients = $this->recipients();
        $failed = [];
        foreach ($allowed as $details) {
            $process = $details->route === null ? $this->processWithoutRoute() : '画面 /'.ltrim($details->route, '/');
            foreach ($recipients as $recipient) {
                try {
                    Mail::to($recipient)->sendNow(new FailureNoticeMail($details, $process, $isMalformed));
                } catch (Throwable $exception) {
                    $failed[] = SmtpEncryption::cause($exception);
                }
            }
        }
        if ($failed !== []) {
            FailureNotices::logFailure('エラーの知らせを送れなかった', $failed[0]);
        }
    }

    /**
     * 今、知らせてよいものだけを返し、知らせたことにする
     *
     * @param  list<FailureDetails>  $failures
     * @return list<FailureDetails>
     */
    private function countAllowed(array $failures): array
    {
        $cache = $this->cache->store();
        $now = CarbonImmutable::now()->getTimestamp();
        $stored = $cache->get(self::CACHE_KEY);
        $recent = array_filter(is_array($stored) ? $stored : [], fn (mixed $sentAt): bool => is_int($sentAt) && $sentAt > $now - self::INTERVAL_SECONDS);

        $allowed = [];
        foreach ($failures as $details) {
            if (! isset($recent[$details->key]) && count($recent) < self::MAX_PER_INTERVAL) {
                $recent[$details->key] = $now;
                $allowed[] = $details;
            }
        }
        // 控えられないまま送ると、歯止めが無くなる。直るまで、エラーのたびに、送れなかったログが1行ずつ出る
        if ($allowed !== [] && ! $cache->put(self::CACHE_KEY, $recent, self::INTERVAL_SECONDS)) {
            throw new RuntimeException('知らせた回数をキャッシュに書けない');
        }

        return $allowed;
    }

    /**
     * @return list<string>
     */
    private function recipients(): array
    {
        $custom = $this->address->custom();

        return $custom !== null ? [$custom] : array_values(User::query()->where('role', UserRole::Owner)->orderBy('id')->get(['id', 'email'])->map(fn (User $owner): string => $owner->email)->all());
    }

    /**
     * ルートが決まっていないときの、動いていた処理。コマンドは、登録のある名前だけを書く（引数と打ち間違いには、個人情報が入りうる）
     */
    private function processWithoutRoute(): string
    {
        if (! $this->app->runningInConsole()) {
            return '画面（どの画面かが決まる前）';
        }
        $name = (new ArgvInput)->getFirstArgument();

        return $name !== null && array_key_exists($name, Artisan::all()) ? "コマンド {$name}" : 'コマンド（名前は分からない）';
    }
}
