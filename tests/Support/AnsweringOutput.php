<?php

namespace Tests\Support;

use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\Question;

/**
 * コマンドの質問に、決めた答えを順に返す出力（ExecPlan 007 U4）。
 *
 * PendingCommand は質問の文しか比べず、例外を外へ投げ直すので、質問の設定（表示しない入力か）を見るときと、
 * コンソールのカーネルを通して終了コード・例外の報告・表示を見るときに使う。書いたものは output() で読める（読むと空になる）
 */
final class AnsweringOutput extends OutputStyle
{
    /** @var list<Question> */
    public array $questions = [];

    private BufferedOutput $buffer;

    /**
     * @param  list<string>  $answers
     */
    public function __construct(private array $answers)
    {
        $this->buffer = new BufferedOutput;
        parent::__construct(new ArrayInput([]), $this->buffer);
    }

    public function askQuestion(Question $question): mixed
    {
        $this->questions[] = $question;

        return array_shift($this->answers);
    }

    /**
     * これまでに書いたもの
     */
    public function output(): string
    {
        return $this->buffer->fetch();
    }
}
