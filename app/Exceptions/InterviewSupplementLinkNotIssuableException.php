<?php

namespace App\Exceptions;

use DomainException;

/**
 * 面談の補足を書くリンクを出せないときの例外（ExecPlan 036 U2。App\Actions\IssueInterviewSupplementLink）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class InterviewSupplementLinkNotIssuableException extends DomainException {}
