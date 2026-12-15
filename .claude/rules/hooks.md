---
paths:
  - ".claude/hooks/**"
  - ".claude/settings.json"
  - ".claude/scripts/tests/**"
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

CI（`.github/workflows/claude_hooks.yml`）も同じ3本を回す。

## stdin は `$(cat)` で読む

Claude Code はフックの stdin をソケットで渡す。`cat /dev/stdin` は ENXIO で失敗し、
入力が空のまま判定が進む。**新しいフックも `INPUT=$(cat)` で読む。**

## 判定できないときの倒し方

- `block-destructive` は守りなので **fail-closed**。python3 が無ければ全て deny する
- `conversation-history-guard` はキャッシュ効率の保護なので **fail-open**。判定できなければ通すが、**通した理由を `systemMessage` で利用者へ出す**（黙って通さない）
- 区切りをクォートしないヒアドキュメント・here-string の中の置換は実行される。走査はパーサの `command.expansions` も辿る
- `settings.json` の登録は、フック本体が無ければ止める（起動したディレクトリが消えた場合に気づくため）
