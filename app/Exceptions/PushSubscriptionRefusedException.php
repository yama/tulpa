<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 端末の登録を断ったときの例外（ExecPlan 037 U2）。文は画面にそのまま出すので、送られた値を含めない
 */
final class PushSubscriptionRefusedException extends RuntimeException
{
    public const ENDPOINT = 'このブラウザでは、差戻しの通知を使えません。使えるのは、Google か Apple のサーバーで通知を受け取るブラウザだけです。';

    public const SERVER_KEY = '通知の設定が変わっています。この画面を開き直してから、もう一度押してください。';

    public const PASSWORD_CHANGED = 'パスワードが変わったので、登録していません。この画面を開き直し、ログインし直してから、もう一度押してください。';

    public const MALFORMED = 'ブラウザから受け取った登録の内容を読めませんでした。この画面を開き直してから、もう一度押してください。';
}
