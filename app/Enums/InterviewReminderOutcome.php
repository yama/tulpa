<?php

namespace App\Enums;

/**
 * 面談のリマインダーを1人へ自動で送ろうとした結果（ExecPlan 038 U2）。端末に出す件数と、終了コードを決めるために使い、DB には残さない
 */
enum InterviewReminderOutcome
{
    // 送る番でない（対象を調べた後に、日時・状態などが変わったか、もう知らせてある）。記録は増えていない
    case NotDue;
    case Sent;
    case Failed;
    case Skipped;
    // 送っている間に、見込みが消された
    case Removed;
    // 送った後の処理が思わぬ形で失敗し、記録が「送信前」のまま
    case Unfinished;
}
