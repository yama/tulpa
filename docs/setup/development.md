# 開発環境セットアップ

この文書は、Tulpa のコードや設計をローカルで確認したい開発者向けの暫定セットアップ手順です。

Tulpa はまだ開発中です。ここに書く内容は、完成版アプリの導入手順ではなく、実装作業やローカル確認のための手順として扱います。

---

## 現在の状態

Laravel はまだ導入していません。導入は ExecPlan 006（Laravel 基盤と品質ゲート）で行い、そのときにこの文書へ具体的なコマンドを書きます。

---

## 前提

- Docker（Laravel Sail を動かすため）
- Git
- python3（開発ハーネスのフックとスクリプトが使う）

開発環境は Laravel Sail で動かします。PHP・Composer・Node.js・MySQL はコンテナ内で動かし、ホストへ入れて回しません。開発用の DB は MySQL 8.0 です。MariaDB 10.6 との互換は CI で確かめます（この検査は ExecPlan 006 で導入します。今の CI は、すべての PR で回る `harness` ワークフローだけです。`harness` は検証の入口 `scripts/verify.sh` 経由で、ハーネスの全スイート（ExecPlan の書式検査、`plans.py` の単体テスト、フックのテスト3本、`verify.sh` 自身・`merge-pr.sh`・`execplan-run` のスクリプトのテスト）を回します）。

技術スタックの正本は [../requirements.md](../requirements.md) の「6. 技術スタック」です。

---

## 注意点

- この手順はローカル開発用です
- Tailwind CSS などの生成物（`public/build`）はリポジトリに含めます。CSS やフロントエンドのソースを変えたら、Sail 内でビルドし、生成物もコミットします（CI が差分を検査します。この検査も ExecPlan 006 で導入します）
- 本番導入時の手順、バックアップ、ログ運用、障害対応は別文書で整理します
- 共有ホスティング前提の導入制約は [../architecture/hosting-and-operations-constraints.md](../architecture/hosting-and-operations-constraints.md) を参照してください
