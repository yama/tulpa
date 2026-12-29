<?php

namespace App\Services;

use App\Exceptions\LinkNotIssuableException;
use Illuminate\Contracts\Foundation\Application;

/**
 * 開いた人がパスワードを決めるリンク（登録リンクなど）を、出してよいか（open-questions.md「2.15」「7.26」）。
 *
 * 本番では、APP_URL が https:// で始まるときだけ出す。暗号化しない通信では、リンクとパスワードが途中で読まれうるため。
 * 見るのは設定だけで、要求のスキームと Host は見ない（送る側が変えられるため）。大文字の HTTPS:// など、書き方の違うものは出さない側に倒す。
 * 既に渡したリンクが使えるかは、ここでは決めない
 */
final class LinkIssuance
{
    /** 画面にそのまま出す理由と直し方。どのリンクにも合う文にする */
    public const REFUSAL = '本番の URL が https:// で始まる設定になっていないので、リンクを出せません。Tulpa を導入した人が、HTTPS で公開し、.env の APP_URL を https:// で始まる URL に直すと、出せるようになります。';

    private const SECURE_PREFIX = 'https://';

    public function __construct(private readonly Application $app) {}

    /**
     * 出せない理由と直し方。出せるなら null（画面は、操作の前にこれを見せる）
     */
    public function refusal(): ?string
    {
        if (! $this->app->environment('production') || str_starts_with(config()->string('app.url'), self::SECURE_PREFIX)) {
            return null;
        }

        return self::REFUSAL;
    }

    /**
     * リンクを出す操作（Action）が、何かを変える前に呼ぶ
     *
     * @throws LinkNotIssuableException 出せない
     */
    public function assertIssuable(): void
    {
        $refusal = $this->refusal();

        if ($refusal !== null) {
            throw new LinkNotIssuableException($refusal);
        }
    }
}
