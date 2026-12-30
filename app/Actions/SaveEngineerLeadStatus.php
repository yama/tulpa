<?php

namespace App\Actions;

use App\Enums\EngineerLeadStatus;
use App\Exceptions\EngineerLeadStatusChangedException;
use App\Models\EngineerLead;
use Illuminate\Support\Facades\DB;

/**
 * 見込みエンジニアの状態を変える（ExecPlan 029 U1。access-control-and-roles.md「6.11」）。どれからどれへも、いつでも変えられる。
 * 行ってよい人かは、呼ぶ側が先に確かめる（EngineerLeadPolicy::update）
 *
 * 見込みの行をロックして読み直し、画面を開いた時点の状態（key()）と違えば、上書きせずに EngineerLeadStatusChangedException を投げる
 */
final class SaveEngineerLeadStatus
{
    /** 未判断（列の空）を表す key() */
    public const UNDECIDED = 'undecided';

    /**
     * @param  EngineerLeadStatus|null  $status  null は未判断
     *
     * @throws EngineerLeadStatusChangedException
     */
    public function handle(EngineerLead $lead, string $openedKey, ?EngineerLeadStatus $status): void
    {
        DB::transaction(function () use ($lead, $openedKey, $status): void {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id', 'status']);

            if (self::key($current->status) !== $openedKey) {
                throw EngineerLeadStatusChangedException::from($current, wasOpenedKeySent: $openedKey !== '');
            }

            $current->forceFill(['status' => $status])->save();
        });
    }

    /**
     * 状態を表す文字列。画面が、選択肢の値と、開いた時点の状態の隠し欄に使う
     */
    public static function key(?EngineerLeadStatus $status): string
    {
        return $status->value ?? self::UNDECIDED;
    }
}
