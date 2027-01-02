<?php

namespace App\Services;

use App\Exceptions\OutboundMailBlockedException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use Throwable;

/**
 * 既定のメーラーが「送れる設定」かの判定（ExecPlan 026 U2。open-questions.md「2.12」「7.26」）。メールを送る機能は、送る前にこれを見る。
 *
 * - 見るのはメーラーの名前でなく、実際に使われる transport（MAIL_URL を解いた後。failover・roundrobin は中のメーラーを入れ子まで）
 * - 本番では、外へ届かない設定と、送信サーバーとの暗号化を切る設定、受け取った人が安全に開けないリンクになる設定を断る
 * - 本番以外では、外へ送らない transport と、開発環境の Mailpit だけが「送れる設定」。守りそのものは OutboundMailManager が行う
 * - 送信サーバーに届くかは確かめない（tulpa:mail-test で確かめる）
 * - デモの間は、設定によらず送れない（ExecPlan 040 U2）。設定を直しても送れないので、ほかの理由は並べない
 */
final class MailSettings
{
    public const HTTPS_REFUSAL = '本番の URL が https:// で始まる設定になっていません。メールの中のリンクと、開いた人が入れるパスワードが、通信の途中で読まれることがあります。Web サーバーに証明書を入れて HTTPS で公開し、.env の APP_URL を https:// で始まる URL に直してください。';

    public const LOCALHOST_REFUSAL = '本番の URL のホストが localhost のままです（受け取った人の端末では、メールの中のリンクを開けません）。.env の APP_URL を、実際に公開している URL に直してください。';

    public const FROM_REFUSAL = '送信元のメールアドレスが、空か見本（example.com）のままです。.env の MAIL_FROM_ADDRESS を、送信に使うメールアドレスに直してください。';

    private readonly OutboundMailManager $manager;

    public function __construct(private readonly Application $app, private readonly LinkIssuance $links, private readonly DemoMode $demo)
    {
        // 設定を読むためだけに使う。コンテナの mail.manager は、Mail::fake() の間は別の物になる
        $this->manager = new OutboundMailManager($app);
    }

    public function isSendable(): bool
    {
        return $this->refusals() === [];
    }

    /**
     * 既定のメーラーが、開発環境の Mailpit か。送れる設定のときに呼ぶ
     */
    public function isMailpit(): bool
    {
        return $this->manager->isMailpit($this->manager->resolvedConfig(config()->string('mail.default')) ?? []);
    }

    /**
     * 送れない理由と直し方のすべて。送れる設定なら空。設定の値（パスワードなど）は含まない
     *
     * @return list<string>
     */
    public function refusals(): array
    {
        $demoRefusal = $this->demo->sendingRefusal();
        if ($demoRefusal !== null) {
            return [$demoRefusal];
        }

        // MAIL_MAILER=null と書くと null になる
        $default = config('mail.default');
        $name = is_string($default) ? $default : '';
        $refusals = $this->mailerRefusals($name, []);
        if (! $this->isProduction()) {
            return $refusals;
        }

        if (! $this->hasRealFrom($name)) {
            $refusals[] = self::FROM_REFUSAL;
        }
        if ($this->links->localhostRefusal() !== null) {
            $refusals[] = self::LOCALHOST_REFUSAL;
        }
        if ($this->links->refusal() !== null) {
            $refusals[] = self::HTTPS_REFUSAL;
        }

        return $refusals;
    }

    /**
     * @param  list<string>  $parents  たどってきた failover・roundrobin のメーラーの名前
     * @return list<string>
     */
    private function mailerRefusals(string $name, array $parents): array
    {
        if (in_array($name, $parents, true)) {
            return ["メーラー {$name} が、自分自身を中に含んでいます。config/mail.php の mailers を直してください。"];
        }
        try {
            $config = $this->manager->resolvedConfig($name);
        } catch (Throwable) {
            return ["メーラー {$name} の URL の形が正しくありません。.env の MAIL_URL を直してください。"];
        }
        if ($config === null) {
            return ["メーラー {$name} の定義がありません。.env の MAIL_MAILER か、config/mail.php の mailers を直してください。"];
        }
        $transport = $config['transport'] ?? null;
        if (! is_string($transport) || trim($transport) === '') {
            return ["メーラー {$name} の送り方が決まっていません。.env の MAIL_URL を使わないなら、その行を消してください。"];
        }

        if ($this->manager->isMailpit($config)) {
            return [];
        }

        // Laravel は、大文字や区切りの違う綴りも同じ transport として作る
        $kind = strtolower(Str::camel($transport));
        if (! $this->isProduction() && ! in_array($transport, [...OutboundMailManager::LOCAL, ...OutboundMailManager::GROUPS], true)) {
            return [OutboundMailBlockedException::MESSAGE];
        }
        if (in_array($kind, OutboundMailManager::GROUPS, true)) {
            return $this->groupRefusals($name, $config['mailers'] ?? null, [...$parents, $name]);
        }
        if ($this->isProduction() && in_array($kind, OutboundMailManager::LOCAL, true)) {
            return ["メーラー {$name} は、メールを外へ送りません（{$kind}）。本番で使うと、届かないうえに、メールの中のリンクがログに残ることがあります。.env の MAIL_MAILER を smtp にするなど、送信サーバーへ渡すメーラーだけを使ってください。"];
        }
        $disabled = $kind === 'smtp' ? SmtpEncryption::disabledOptions($config) : [];
        if ($disabled !== []) {
            return ["メーラー {$name} に、送信サーバーとの暗号化か証明書の確かめを切る設定（".implode('・', $disabled).'）があります。本番では、暗号化しない通信では送りません。.env の MAIL_URL か config/mail.php から、その設定を消し、暗号化に対応した送信サーバーを使ってください。'];
        }

        return [];
    }

    /**
     * @param  list<string>  $parents
     * @return list<string>
     */
    private function groupRefusals(string $name, mixed $children, array $parents): array
    {
        if (! is_array($children) || $children === []) {
            return ["メーラー {$name} の中に、送るためのメーラーがありません。config/mail.php の {$name} の mailers を直してください。"];
        }

        $refusals = [];
        foreach ($children as $child) {
            array_push($refusals, ...$this->mailerRefusals(is_string($child) ? $child : '', $parents));
        }

        return array_values(array_unique($refusals));
    }

    /**
     * 送信元は、メーラーの設定にあればそれが、無ければ mail.from が使われる
     */
    private function hasRealFrom(string $name): bool
    {
        try {
            $from = $this->manager->resolvedConfig($name)['from'] ?? config('mail.from');
        } catch (Throwable) {
            $from = config('mail.from');
        }
        $address = is_array($from) ? ($from['address'] ?? null) : null;

        return is_string($address) && trim($address) !== '' && preg_match('/@(.+\.)?example\.com\.?\s*\z/i', $address) !== 1;
    }

    private function isProduction(): bool
    {
        return $this->app->environment('production');
    }
}
