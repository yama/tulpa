<?php

namespace App\Enums;

/**
 * 面談の補足が、どこから届いたか（ExecPlan 036 U1。access-control-and-roles.md「6.16」「6.18」）。
 * 書く操作が必ず入れる。入れ忘れは DB が拒否する（本人が書いた文に見せないため）
 */
enum InterviewSupplementSource: string
{
    /** 正式登録した本人が、ログインして書いた */
    case Engineer = 'engineer';

    /** 正式登録の前に渡したリンクから届いた。本人が書いたかは確かめていない */
    case Link = 'link';
}
