<?php

namespace App\Enums;

/**
 * パスワードの再設定の記録に残す出来事の種類（ExecPlan 026 U1。access-control-and-roles.md「6.9」）
 */
enum PasswordResetEventType: string
{
    // 再設定リンクを出した
    case LinkIssued = 'link_issued';
    // リンクから、本人がパスワードを決め直した
    case Completed = 'completed';
}
