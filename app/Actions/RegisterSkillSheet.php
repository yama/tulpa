<?php

namespace App\Actions;

use App\Exceptions\StaleSkillSheetException;
use App\Models\Engineer;
use App\Models\SkillSheet;
use Illuminate\Support\Facades\DB;

/**
 * エンジニアのスキルシートを、まだ無いときに登録する（ExecPlan 018 U1。ui-and-screen-design.md「3.1」、open-questions.md「2.4」）。
 *
 * - 持ち主は、渡されたエンジニア。送られた値からは決めない
 * - 登録済みで、内容が同じなら、何も変えずに成功とする（2回押しの2つ目）。違えば、何も変えずに拒否する
 * - エンジニアの行をロックしてから登録済みかを読む。同時に2つ届いても1つずつ通るので、1人1件の一意制約の違反にならない。
 *   外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように。ContractRules）
 */
final class RegisterSkillSheet
{
    /**
     * 画面を開いた後に、別の画面で違う内容が登録されていたときの文
     */
    public const ALREADY_REGISTERED = '画面を開いた後に、別の画面でスキルシートが登録されています。入力した内容は保存していません。登録済みの内容と見比べてください。';

    /**
     * @param  array{skills: string, ai_skills: ?string, experience: ?string}  $content
     *
     * @throws StaleSkillSheetException 違う内容が登録済み
     */
    public function handle(Engineer $engineer, array $content): SkillSheet
    {
        return DB::transaction(function () use ($engineer, $content): SkillSheet {
            ContractRules::lockEngineer($engineer->id);
            $current = self::current($engineer);

            if ($current !== null) {
                return $current->only(['skills', 'ai_skills', 'experience']) === $content
                    ? $current
                    : throw new StaleSkillSheetException(self::ALREADY_REGISTERED);
            }

            $skillSheet = new SkillSheet($content);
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
        return $engineer->skillSheet()->first(['id', 'engineer_id', 'skills', 'ai_skills', 'experience']);
    }
}
