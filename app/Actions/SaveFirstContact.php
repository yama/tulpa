<?php

namespace App\Actions;

use App\Enums\FirstContactMethod;
use App\Exceptions\FirstContactChangedException;
use App\Models\EngineerLead;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * 見込みエンジニアの初回連絡を、記録する・直す・未実施に戻す（ExecPlan 028 U3。open-questions.md「2.14」）。1人につき1件。
 * 行ってよい人かは、呼ぶ側が先に確かめる（EngineerLeadPolicy::update）。日時が未来でないことと手段の値は、入力の検査が確かめる
 *
 * 見込みの行をロックして読み直し、画面を開いた時点の記録（openedKey()）と違えば、上書きせずに FirstContactChangedException を投げる
 */
final class SaveFirstContact
{
    /** 未実施のときの openedKey() */
    private const NOT_CONTACTED = 'none';

    /**
     * 記録するか、直す
     *
     * @throws FirstContactChangedException
     */
    public function handle(EngineerLead $lead, string $openedKey, CarbonInterface $contactedAt, FirstContactMethod $method): void
    {
        $this->save($lead, $openedKey, $contactedAt, $method);
    }

    /**
     * 未実施に戻す
     *
     * @throws FirstContactChangedException
     */
    public function clear(EngineerLead $lead, string $openedKey): void
    {
        $this->save($lead, $openedKey, null, null);
    }

    /**
     * 今の記録を表す文字列。画面が隠し欄に入れて送る
     */
    public static function openedKey(EngineerLead $lead): string
    {
        return $lead->first_contacted_at === null
            ? self::NOT_CONTACTED
            : $lead->first_contacted_at->format('Y-m-d H:i:s').' '.$lead->first_contact_method?->value;
    }

    private function save(EngineerLead $lead, string $openedKey, ?CarbonInterface $contactedAt, ?FirstContactMethod $method): void
    {
        DB::transaction(function () use ($lead, $openedKey, $contactedAt, $method): void {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id', 'first_contacted_at', 'first_contact_method']);

            if (self::openedKey($current) !== $openedKey) {
                throw FirstContactChangedException::from($current, wasRecorded: $openedKey === '' ? null : $openedKey !== self::NOT_CONTACTED);
            }

            $current->forceFill(['first_contacted_at' => $contactedAt, 'first_contact_method' => $method])->save();
        });
    }
}
