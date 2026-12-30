<?php

namespace App\Actions;

use App\Exceptions\EngineerLeadNotSavedException;
use App\Exceptions\EngineerLeadRecordChangedException;
use App\Exceptions\NextActionNotSettableException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\View\EngineerLeadDisplay;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * 見込みエンジニアの次のアクション期日を入れる・変える・空にする（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。
 * 行ってよい人かは、呼ぶ側が先に確かめる（EngineerLeadPolicy::update）
 *
 * - 見込みの行をロックして読み直し、画面を開いた時点の期日（openedKey()）と違えば、上書きしない
 * - 正式登録済みなら、空にすることだけができる。正式登録は見込みの行を外部キーで参照するので、ロックの間に割り込まない
 */
final class SaveNextActionDate
{
    /** 期日が空のときの openedKey() */
    private const EMPTY = 'none';

    /**
     * @throws EngineerLeadRecordChangedException
     * @throws NextActionNotSettableException
     * @throws EngineerLeadNotSavedException
     */
    public function handle(EngineerLead $lead, string $openedKey, #[SensitiveParameter] ?CarbonInterface $date): void
    {
        DB::transaction(function () use ($lead, $openedKey, $date): void {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id', 'next_action_on']);

            if (self::openedKey($current) !== $openedKey) {
                throw EngineerLeadRecordChangedException::under(EngineerLeadDisplay::NEXT_ACTION, wasOpenedKeySent: $openedKey !== '');
            }

            // 今と同じ期日の送り直しは、変えないので断らない
            if ($date !== null && $date->format('Y-m-d') !== $openedKey && Engineer::query()->where('engineer_lead_id', $current->id)->exists()) {
                throw NextActionNotSettableException::registered();
            }

            try {
                $current->forceFill(['next_action_on' => $date])->save();
            } catch (QueryException $exception) {
                throw EngineerLeadNotSavedException::from($exception);
            }
        });
    }

    /**
     * 今の期日を表す文字列。画面が隠し欄に入れて送る
     */
    public static function openedKey(EngineerLead $lead): string
    {
        return $lead->next_action_on?->format('Y-m-d') ?? self::EMPTY;
    }
}
