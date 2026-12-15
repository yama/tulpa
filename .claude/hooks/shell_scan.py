"""コマンド文字列を、フックが判定できる形へ分解する共有部。

**解析は `block-destructive.py` のパーサ（`parse_script`）に任せる。**
フックごとに自前の走査を書くと、同じクラスの欠陥（クォート内の `<<EOF` を開始記号と
誤認する・コメントやヒアドキュメント本文を残り全部まで捨てる・算術展開の `<<` を
ヒアドキュメントと読む・区切り語の読み違い・行継続の先掛け・終端の比較の誤り）を
フックの数だけ持つことになる。

**「実行されないテキスト」の切り出しを誤ると、誤爆ではなく「すり抜け」になる。**
本文やコメントを行末までで終わらせず残り全部を捨ててしまうと、後続の読み取りが
検査されない。**黙って通るので、テストの deny 側が無いと気づけない。**

パーサ側の `Command.redirects`（リダイレクトの対象語）はこちらのためにある。
あちらは「どのコマンドが何を**対象に**走るか」を解くため対象語を引数から外す設計で、
`cat < <パス>` のような「**読む**」形を見たいこちらとは必要なものが逆になる。

検証は `.claude/scripts/tests/test-conversation-history-guard.sh`（誤爆と検知の両方を持つ）。
**ここを触ったら、これを使うフックのテストすべてと `test-block-destructive.sh` を走らせる。**
"""

import importlib.util
import os
import re

# `FOO=bar cmd` の前置き。判定側が読み飛ばすのに使う
ENV_ASSIGN = re.compile(r"^[A-Za-z_][A-Za-z0-9_]*=")

# 置換の入れ子を辿る深さ。`block-destructive.py` の MAX_DEPTH と同じ考え方
MAX_DEPTH = 3

_parser = None


def parser():
    """`block-destructive.py` を読み込む。

    **ファイル名にハイフンがあるので `import` できない。** 同じディレクトリなので
    パスを組んで読む。1プロセスで1回だけ読む（フックは1コマンドにつき1プロセス）。
    """
    global _parser
    if _parser is None:
        path = os.path.join(os.path.dirname(os.path.abspath(__file__)),
                            "block-destructive.py")
        spec = importlib.util.spec_from_file_location("block_destructive", path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        _parser = module
    return _parser


def _texts_of(word, bd):
    """語から取れるテキストを全部返す。

    `word_texts()` はリテラル値と置換の中身を返すが、**展開できない部分を落とす** ——
    `$CLAUDE_CONFIG_DIR/projects/x.jsonl` の `value` から変数名が消える。
    パスの出現を探す用途では綴りそのもの（`raw`）が要るので足す。
    クォートを剥がした形も入れる（`"$VAR/..."` のように括られていても当てられるように）。
    """
    texts = list(bd.word_texts(word))
    if word.raw:
        texts.append(word.raw)
        stripped = word.raw.replace('"', "").replace("'", "")
        if stripped != word.raw:
            texts.append(stripped)
    return texts


def _walk(text, bd, out, depth=0):
    if depth > MAX_DEPTH:
        return
    for pipeline in bd.parse_script(text):
        for command in pipeline:
            words = list(command.words)
            # **リダイレクトの対象語も「読む」対象になりうる**（`jq . < <パス>`）。
            # 引数の並び（値のほう）には入れない —— フラグの読み飛ばしが狂う
            targets = [w for w in command.redirects if w is not None]
            texts = []
            for word in words + targets:
                texts.extend(_texts_of(word, bd))
            out.append(([w.value for w in words], texts))
            # 置換の中身は別のコマンド。**ヒアドキュメント本文そのものは辿らない**（実行ではない）。
            # ただし区切りをクォートしないヒアドキュメント・here-string の中の置換は実行される。
            # パーサはそれを `command.expansions` に入れるので、そちらも辿る
            subs = [sub for word in words + targets for sub in word.subs]
            for sub in command.expansions:
                if sub not in subs:
                    subs.append(sub)
            for sub in subs:
                _walk(sub, bd, out, depth + 1)


def commands(text):
    """コマンドごとに `(語の値の並び, 判定に使うテキスト全部)` を返す。

    **判定できないときは `None`。** 空リストを返してはいけない ——
    「コマンドが無い」と区別できず、フックが黙って全通過へ倒れたことに気づけなくなる。
    """
    try:
        out = []
        _walk(text, parser(), out)
        return out
    except Exception:
        return None
