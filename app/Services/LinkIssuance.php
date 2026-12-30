<?php

namespace App\Services;

use App\Exceptions\LinkNotIssuableException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Routing\UrlGenerator;
use SensitiveParameter;

/**
 * 開いた人がパスワードを決めるリンク（登録リンクなど）を、出してよいかと、渡す URL（open-questions.md「2.15」「7.26」）。
 *
 * 本番では、APP_URL が https:// で始まるときだけ出す。暗号化しない通信では、リンクとパスワードが途中で読まれうるため。
 * 見るのは設定だけで、要求のスキームと Host は見ない（送る側が変えられるため）。大文字の HTTPS:// など、書き方の違うものは出さない側に倒す。
 * 既に渡したリンクが使えるかは、ここでは決めない
 */
final class LinkIssuance
{
    /** 画面にそのまま出す理由と直し方。どのリンクにも合う文にする */
    public const REFUSAL = '本番の URL が https:// で始まる設定になっていないので、リンクを出せません。Tulpa を導入した人が、HTTPS で公開し、.env の APP_URL を https:// で始まる URL に直すと、出せるようになります。';

    /** 再設定リンクを出せない理由と直し方（APP_URL が見本のまま） */
    public const LOCALHOST_REFUSAL = '本番の URL のホストが localhost のままなので、リンクを出せません（本人の端末では開けないリンクになります）。.env の APP_URL を、実際に公開している URL に直してください。';

    private const SECURE_PREFIX = 'https://';

    public function __construct(private readonly Application $app, private readonly UrlGenerator $urls) {}

    /**
     * 出せない理由と直し方。出せるなら null（画面は、操作の前にこれを見せる）
     */
    public function refusal(): ?string
    {
        if (! $this->isProduction() || str_starts_with(config()->string('app.url'), self::SECURE_PREFIX)) {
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

    /**
     * 本番で APP_URL のホストが localhost のときの理由と直し方（https:// でも）。そうでなければ null。
     * 登録リンクには使わない（open-questions.md「2.15」）
     */
    public function localhostRefusal(): ?string
    {
        $url = config()->string('app.url');
        // スキームの無い URL は、// を補わないとホストを読めない
        $host = parse_url(str_contains($url, '//') ? $url : '//'.$url, PHP_URL_HOST);

        return $this->isProduction() && is_string($host) && strtolower($host) === 'localhost' ? self::LOCALHOST_REFUSAL : null;
    }

    /**
     * 再設定リンクを出す操作（Action）が、何かを変える前に呼ぶ
     *
     * @throws LinkNotIssuableException APP_URL のホストが localhost の本番
     */
    public function assertNotLocalhost(): void
    {
        $refusal = $this->localhostRefusal();

        if ($refusal !== null) {
            throw new LinkNotIssuableException($refusal);
        }
    }

    /**
     * 人に渡すリンクの URL。出してよいかは確かめない（先に refusal か assertIssuable を使う）。
     *
     * 本番では APP_URL から作る。開いている URL から作ると、要求のスキームや Host しだいで、http:// や別のホストのリンクになるため。
     * 本番以外では、開いている URL から作る（Sail のポートや、実機から開いた URL のまま使えるように）
     *
     * @param  array<string, string>  $parameters
     */
    public function url(string $route, #[SensitiveParameter] array $parameters): string
    {
        if (! $this->isProduction()) {
            return $this->urls->route($route, $parameters);
        }

        return $this->publicUrl($route, $parameters);
    }

    /**
     * メールに書くリンクの URL。本番かによらず APP_URL から作る。
     * 頼む人はログインしていないので、開いている URL から作ると、要求の Host しだいで、別のサイトへ誘うリンクを本人へ送れるため
     *
     * @param  array<string, string>  $parameters
     */
    public function publicUrl(string $route, #[SensitiveParameter] array $parameters): string
    {
        return rtrim(config()->string('app.url'), '/').$this->urls->route($route, $parameters, absolute: false);
    }

    private function isProduction(): bool
    {
        return $this->app->environment('production');
    }
}
