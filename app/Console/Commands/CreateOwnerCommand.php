<?php

namespace App\Console\Commands;

use App\Actions\CreateFirstOwner;
use App\Services\FirstOwnerTurn;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Question\Question;

/**
 * 最初のオーナーを作る（ExecPlan 007 U4。access-control-and-roles.md「6.5」）。使い方は docs/setup/installation.md
 *
 * 名前・メールアドレス・パスワードを対話で聞く。パスワードは引数やオプションでは受けない（シェルの履歴とプロセスの
 * 一覧に残るため）。表示しない入力で2回聞き、表示しない入力ができない端末では聞かずに失敗する。前後の空白は削らない
 * （ログインの画面もパスワードの空白を削らないため）。パスワードは出力しない
 */
final class CreateOwnerCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'tulpa:create-owner';

    /**
     * @var string
     */
    protected $description = '最初のオーナーを作る（オーナーが既にいれば何も作らずに失敗する）';

    public function handle(CreateFirstOwner $createFirstOwner): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('入力を対話で聞くので、--no-interaction を付けずに端末から実行してください。');

            return self::FAILURE;
        }

        if ($createFirstOwner->ownerExists()) {
            $this->error(FirstOwnerTurn::EXISTS);

            return self::FAILURE;
        }

        $name = $this->askText('名前');
        $email = $this->askText('メールアドレス');
        $password = $this->askHidden('パスワード（12文字以上。入力は表示しない）');
        $confirmation = $this->askHidden('パスワード（確認のため、もう一度）');

        try {
            $user = $createFirstOwner->handle($name, $email, $password, $confirmation);
        } catch (ValidationException $exception) {
            foreach ($exception->validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $this->info("オーナーを作りました。{$user->email} でログインできます。");

        return self::SUCCESS;
    }

    private function askText(string $label): string
    {
        $answer = $this->ask($label);

        return is_string($answer) ? $answer : '';
    }

    /**
     * 表示しない入力で聞く。表示しない入力ができなければ、表示して聞く代わりに例外にする（setHiddenFallback(false)）
     *
     * 前後の空白もパスワードの一部なので削らない（setTrimmable(false)）。そうすると、端末で押した Enter の改行も答えに残るので、最後の1つだけを外す
     */
    private function askHidden(string $label): string
    {
        $question = (new Question($label))
            ->setHidden(true)
            ->setHiddenFallback(false)
            ->setTrimmable(false);
        $answer = $this->output->askQuestion($question);

        return is_string($answer) ? (string) preg_replace('/\r?\n\z/', '', $answer) : '';
    }
}
