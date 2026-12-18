---
paths:
  - ".claude/hooks/**"
  - ".claude/settings.json"
  - ".claude/scripts/tests/**"
  - "scripts/verify.sh"
  - "scripts/merge-pr.sh"
---

# フックの規則

## 判定・表示を触ったら必ずテストを走らせる

| 触ったもの | 走らせるテスト |
|---|---|
| `block-destructive.sh` / `.py`・`worktree_usage.py` | `test-block-destructive.sh` |
| `conversation-history-guard.sh` / `.py` | `test-conversation-history-guard.sh` |
| `shell_scan.py`（2本が共有） | 上の2本と `test-hook-entry.sh`（3本すべて） |
| `.claude/settings.json` のフック登録 | `test-hook-entry.sh` |

```bash
bash .claude/scripts/tests/test-block-destructive.sh
bash .claude/scripts/tests/test-conversation-history-guard.sh
bash .claude/scripts/tests/test-hook-entry.sh
```

CI では `harness` ワークフロー（`.github/workflows/harness.yml`）が `scripts/verify.sh` 経由で同じ3本をすべての PR で回す。

## stdin は `$(cat)` で読む

Claude Code はフックの stdin をソケットで渡す。`cat /dev/stdin` は ENXIO で失敗し、
入力が空のまま判定が進む。**新しいフックも `INPUT=$(cat)` で読む。**

## python は隔離モード（`-I`）で起動する

`python3 -c`・`python3 -` は作業ディレクトリを sys.path の先頭に置き、PYTHONPATH も読む。
ブランチのルートに偽の `subprocess.py`・`json.py` を置かれると標準ライブラリより先に読まれ、
判定を外せる。**フックと守りのスクリプト（`scripts/verify.sh` の記録・`scripts/merge-pr.sh` の判定）から呼ぶ python は
`python3 -I` にし、子プロセスにも `-I` を渡す。**
-I はスクリプトのディレクトリも sys.path に置かないので、隣のモジュールはパスを組んで読む
（`importlib.util.spec_from_file_location`）。テストは偽のモジュールを作業ディレクトリと
PYTHONPATH の両方に置いて確かめる（`test-block-destructive.sh` の I-1）

## 判定できないときの倒し方

- `block-destructive` は守りなので **fail-closed**。python3 が無ければ全て deny する
- `conversation-history-guard` はキャッシュ効率の保護なので **fail-open**。判定できなければ通すが、**通した理由を `systemMessage` で利用者へ出す**（黙って通さない）
- 区切りをクォートしないヒアドキュメント・here-string の中の置換は実行される。走査はパーサの `command.expansions` も辿る
- `settings.json` の登録は、フック本体が無ければ止める（起動したディレクトリが消えた場合に気づくため）
- `block-destructive` の判定は入口で 7 秒の期限を python3 で切る（`timeout` コマンドに頼らない。無い環境で期限なしになるため）。期限切れの子は止めたら待たない（割り込めない I/O で止まらないことがある）。settings.json の `timeout`（10秒）で外側から打ち切られると拒否が返らず、操作が通常の権限判定へ進むため
- 拒否の理由は JSON エンコーダで埋め、ASCII のバイト列で書き出す（パスのバイトや出力の文字コードで壊さない）。エンコーダが使えないときは、組み込みの `printf` で ASCII だけの固定の拒否 JSON を返し、それも書けなければ終了コード 2。テストは出力をファイルで受け、ASCII として厳密に読み、PreToolUse の拒否 JSON として読めるかまで確かめる（非空なら deny、とは見なさない）
- `reset --hard` の衝突判定は git のパスをバイト列のまま扱い、リポジトリのルート基準の相対パスで調べる。調べられなかったパスは衝突なしと見なさず止める
