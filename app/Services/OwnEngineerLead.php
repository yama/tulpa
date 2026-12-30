<?php

namespace App\Services;

use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * ログインしているエンジニアの「自分の登録」（ExecPlan 034 U1。access-control-and-roles.md「6.16」）。
 *
 * 当たるかの判定は isOwn() だけに置く。登録内容の表示も、それを使うほかの画面と操作も、ここを通す
 */
final class OwnEngineerLead
{
    /** 登録フォームで本人が入力した項目。本人に見せてよいのは、この7つだけ */
    public const SUBMITTED_COLUMNS = ['name', 'email', 'residence', 'years_of_experience', 'skills', 'desired_work_style', 'profile_text'];

    /**
     * $lead が $user の自分の登録か。招待で結ばれていて、メールアドレスが同じこと（大文字と小文字は区別しない）。ロールは見ない（Policy が見る）。
     *
     * User のメールアドレスは ASCII に限っている（User::emailRules()）ので、strtolower で足りる。DB の照合順序で比べると、全角やアクセント記号の
     * 違いまで同じと見なす
     */
    public static function isOwn(User $user, EngineerLead $lead): bool
    {
        $leadId = $user->engineer?->engineer_lead_id;

        return $leadId !== null && $leadId === $lead->id && strtolower($user->email) === strtolower($lead->email);
    }

    /**
     * $user の自分の登録（無ければ null）。取り出すのは、本人が入力した項目と id だけ（担当者の付けた値を、画面に渡さない）
     */
    public static function find(User $user): ?EngineerLead
    {
        $lead = $user->engineer?->engineerLead()->first(['id', ...self::SUBMITTED_COLUMNS]);

        return $lead !== null && self::isOwn($user, $lead) ? $lead : null;
    }

    /**
     * $lead から正式登録された人（まだなら null）。担当者の画面で、isOwn() に渡して、本人に見せているかを出す
     */
    public static function registeredUser(EngineerLead $lead): ?User
    {
        return User::query()
            ->whereHas('engineer', fn (Builder $engineer) => $engineer->where('engineer_lead_id', $lead->id))
            ->with('engineer:id,user_id,engineer_lead_id')
            ->first(['id', 'email']);
    }
}
