# アプリのアイコン

スマホのホーム画面とブラウザのタブに出るアイコンの元の図（ExecPlan 027 U1）。

- `icon.svg`: 角の丸い図。通常のアイコンと `favicon.ico` の元
- `icon-full.svg`: 余白まで塗った図。iOS 用（端末が角を丸め、透明な所を塗るので、透明な所を作らない）と、Android の切り抜き用（maskable）の元

図柄は、左右の弧（エンジニアとエージェント）が中央の円（案件）を囲む形。2つの SVG で同じものを使う。円と弧だけで描き起こしたもので、フォントの字形やアイコン集など他人の素材を含まない。ライセンスはリポジトリの `LICENSE` のとおり。

## 作られるもの

| ファイル | 元 | 使う所 |
|---|---|---|
| `public/app-icons/icon-192.png`・`icon-512.png` | `icon.svg` | マニフェスト（通常） |
| `public/app-icons/icon-maskable-512.png` | `icon-full.svg` | マニフェスト（切り抜き用） |
| `public/app-icons/apple-touch-icon.png`（180×180） | `icon-full.svg` | iOS のホーム画面 |
| `public/favicon.ico`（16・32・48） | `icon.svg` | ブラウザのタブ |

## 作り直し方

SVG を直したら、開発環境の Playwright の Chromium で作り直し、SVG と一緒にコミットする（リポジトリのルートで実行する）。

```bash
./vendor/bin/sail npx --no-install playwright install --only-shell chromium   # 入っていれば何もしない
./vendor/bin/sail node resources/icons/build.mjs
./vendor/bin/sail test tests/Feature/WebAppManifestTest.php
```

作った画像を開いて、次を目で確かめる。

- 切り抜き用の図柄が、中心から半径 40%（512 のうち 204.8）の円に収まっている。外は端末に切り落とされることがある
- `favicon.ico` の 16×16 で、弧と円がつぶれていない

ファイルの名前と画素数を変えるときは、`app/Http/Controllers/WebAppManifestController.php` と `resources/views/layouts/base.blade.php` も直す。iPhone では、アイコンを変えても、ホーム画面に追加し直すまで変わらないことがある。
