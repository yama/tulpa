<?php

namespace App\Enums;

/**
 * 面談メモを見せる相手（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。今は内部メモ（エージェントとオーナーだけ）だけ。
 * 本人向けの画面を作るときは、値を足し、この列で絞って読む（ロードマップ M3 の分割案 14）
 */
enum InterviewNoteAudience: string
{
    case Internal = 'internal';
}
