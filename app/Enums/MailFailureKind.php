<?php

namespace App\Enums;

/**
 * メールを送れなかった理由の種類（ExecPlan 026 U3）。送信サーバーの応答の文は宛先を含みうるので、残すのは種類（ログには番号も）だけにする
 */
enum MailFailureKind
{
    // 送信サーバーが断った（宛先が無い、認証が通らないなど）
    case Refused;
    // 送信サーバーへ渡せなかった（つながらない、応答が無い、failover のどれでも送れないなど）
    case Undelivered;
    // 送信サーバーと、暗号化した通信を始められなかった（対応していない、証明書を確かめられないなど）。認証の値もメールも送っていない
    case Unencrypted;
    // それ以外（送る仕組みやメールの本文を作れないなど）
    case Error;
}
