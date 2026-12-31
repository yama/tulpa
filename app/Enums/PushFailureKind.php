<?php

namespace App\Enums;

/**
 * 差戻しの通知を、その端末へ送れなかったか、送らなかった理由の種類（ExecPlan 037 U4。access-control-and-roles.md「6.19」）。
 * 配信先の URL と応答の本文は残さないので、ログにはこの名前と、応答の状態の番号だけを出す
 */
enum PushFailureKind
{
    // 配信先が「もう無い」と返した（404・410）。登録を消す
    case Gone;
    // 配信先が断った（ほかの 400 番台）
    case Refused;
    // 配信先が別の URL へ送ろうとした。追わない
    case Redirected;
    // 配信先の側の失敗など（ほかの番号）
    case Failed;
    // 配信先につながらないか、時間内に応答が無い
    case Undelivered;
    // 送ってよい配信先でない。通信せずに登録を消す
    case NotAllowed;
    // 前の公開の鍵で作られた登録。通信せずに登録を消す
    case OldKey;
    // ほかの端末に時間がかかり、送り始めなかった
    case OutOfTime;
    // それ以外（送る中身を作れない、DB を読めないなど）
    case Error;

    /**
     * 応答の状態の番号から決める。届いたなら null
     */
    public static function fromStatus(int $status): ?self
    {
        return match (true) {
            $status >= 200 && $status <= 299 => null,
            $status >= 300 && $status <= 399 => self::Redirected,
            $status === 404, $status === 410 => self::Gone,
            $status >= 400 && $status <= 499 => self::Refused,
            default => self::Failed,
        };
    }

    /**
     * もう届くことが無いので、登録を消すか
     */
    public function isPermanent(): bool
    {
        return in_array($this, [self::Gone, self::NotAllowed, self::OldKey], true);
    }
}
