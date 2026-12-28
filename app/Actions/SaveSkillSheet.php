<?php

namespace App\Actions;

use App\Exceptions\StaleSkillSheetException;
use App\Models\Engineer;
use App\Models\SkillSheet;
use Illuminate\Support\Facades\DB;

/**
 * エンジニアのスキルシートを保存する。まだ無ければ登録し、あれば直す（ExecPlan 018 U1・U2。ui-and-screen-design.md「3.1」、open-questions.md「2.4」）。
 *
 * - 持ち主は、渡されたエンジニア。送られた値からは決めない
 * - 今の内容と同じなら、何も変えずに成功とする（2回押しの2つ目）
 * - 画面を開いた時点の内容（openedKey()）と今の内容が違えば、何も変えずに拒否する。別の画面の変更を、気づかずに上書きしない
 * - エンジニアの行をロックしてから今の内容を読む。同時に2つ届いても1つずつ通るので、確かめた後に別の保存が割り込まず、1人1件の一意制約の
 *   違反にもならない。外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように。ContractRules）
 */
final class SaveSkillSheet
{
    /**
     * 画面を開いた後に、別の画面で違う内容が保存されていたときの文
     */
    public const STALE = '画面を開いた後に、別の画面でスキルシートが保存されています。入力した内容は保存していません。今の内容と見比べてから、もう一度保存してください。';

    /** 本人が書く内容の列 */
    private const FIELDS = ['skills', 'ai_skills', 'experience'];

    /**
     * @param  string  $openedKey  画面に見せた時点の内容（openedKey()）
     * @param  array{skills: string, ai_skills: ?string, experience: ?string}  $content
     *
     * @throws StaleSkillSheetException 画面に見せた後に、違う内容が保存されている
     */
    public function handle(Engineer $engineer, string $openedKey, array $content): SkillSheet
    {
        return DB::transaction(function () use ($engineer, $openedKey, $content): SkillSheet {
            ContractRules::lockEngineer($engineer->id);
            $current = self::current($engineer);

            if ($current !== null && $current->only(self::FIELDS) === $content) {
                return $current;
            }

            if ($openedKey !== self::openedKey($current)) {
                throw new StaleSkillSheetException(self::STALE);
            }

            $skillSheet = $current ?? new SkillSheet;
            $skillSheet->fill($content);
            $skillSheet->engineer_id = $engineer->id;
            $skillSheet->save();

            return $skillSheet;
        });
    }

    /**
     * エンジニアの今のスキルシート（無ければ null）。画面と操作が同じものを読む
     */
    public static function current(Engineer $engineer): ?SkillSheet
    {
        return $engineer->skillSheet()->first(['id', 'engineer_id', ...self::FIELDS]);
    }

    /**
     * 画面に見せた時点の内容を表す文字列。未登録（null）も1つの値にする。
     * 内容そのものを送ると、改行・前後の空白・空と null がブラウザとミドルウェアで変わるので、保存済みの値から作ったハッシュを送る
     */
    public static function openedKey(?SkillSheet $skillSheet): string
    {
        return $skillSheet === null
            ? 'unregistered'
            : hash('sha256', json_encode(array_values($skillSheet->only(self::FIELDS)), JSON_THROW_ON_ERROR));
    }
}
