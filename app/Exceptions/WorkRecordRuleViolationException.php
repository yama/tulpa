<?php

namespace App\Exceptions;

use DomainException;

/**
 * 稼働記録の操作（app/Actions の StartWork・EndWork・AddWorkRecord・CloseWorkRecord・CorrectWorkRecord）と稼働報告の操作（SubmitWorkReport・SubmitWorkReportWithFile・ConfirmWorkReport・ReturnWorkReport）が、
 * 稼働記録と稼働報告の規則（work-record-and-report-design.md「3.1」「3.2」「3.6」「3.7」「5.3」〜「5.5」「7」、open-questions.md「2.1」〜「2.3」「2.6」「2.7」「7.15」〜「7.17」）に反したときの例外。文は、反した規則ごとに違う日本語の文で、画面にそのまま出せる。
 * 投げたとき DB は何も変わっていない。呼ぶ側が文のほかの値も要る規則は、これを継ぐ例外にする（WorkReportOutOfPeriodException）
 */
class WorkRecordRuleViolationException extends DomainException {}
