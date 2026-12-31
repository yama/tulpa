<?php

namespace App\Console\Commands;

use App\Services\WebPushSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Minishlink\WebPush\VAPID;

/**
 * 導入する人が、差戻しのプッシュ通知の鍵を作る（ExecPlan 037 U1。access-control-and-roles.md「6.19」）。使い方は docs/setup/installation.md
 *
 * 鍵は端末に出すだけで、.env も DB も変えない。秘密の鍵を出すのはここだけなので、ファイルや記録に残りやすい、対話でない実行では作らない
 */
final class WebPushKeysCommand extends Command
{
    public const NOT_INTERACTIVE = '秘密の鍵を画面に出すので、対話のできる端末から、--no-interaction を付けずに実行してください。鍵は作っていません。';

    public const REPLACE_WARNING = '鍵は既に設定されています。作り直した鍵に入れ替えると、通知を受け取ると選んだ全員が、もう一度受け取ると選び直すことになります。';

    public const REPLACE_QUESTION = '新しい鍵を作りますか？';

    /**
     * @var string
     */
    protected $signature = 'tulpa:web-push-keys';

    /**
     * @var string
     */
    protected $description = '差戻しのプッシュ通知の鍵を作り、.env に貼る2行を出す（.env は書き換えない）';

    public function handle(WebPushSettings $settings): int
    {
        if (! $this->isInteractiveTerminal()) {
            $this->error(self::NOT_INTERACTIVE);

            return self::FAILURE;
        }

        if ($settings->hasAnyKey()) {
            $this->warn(self::REPLACE_WARNING);
            if (! $this->confirm(self::REPLACE_QUESTION)) {
                $this->info('鍵は作っていません。今の設定のままです。');

                return self::SUCCESS;
            }
        }

        $keys = VAPID::createVapidKeys();
        $this->info('鍵を作りました。次の2行を .env に貼ってください（同じ名前の行があれば置き換える）。秘密の鍵（2行目）は、誰にも渡さないでください。');
        $this->line('WEB_PUSH_PUBLIC_KEY='.Arr::string($keys, 'publicKey'));
        $this->line('WEB_PUSH_PRIVATE_KEY='.Arr::string($keys, 'privateKey'));

        return self::SUCCESS;
    }

    /**
     * --no-interaction が無くても、Cron やパイプからの実行は対話でない（Laravel の ConfiguresPrompts と同じ見方）
     */
    private function isInteractiveTerminal(): bool
    {
        return $this->input->isInteractive()
            && ($this->laravel->runningUnitTests() || (defined('STDIN') && stream_isatty(STDIN)));
    }
}
