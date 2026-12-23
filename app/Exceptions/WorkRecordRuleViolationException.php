<?php

namespace App\Exceptions;

use DomainException;

/**
 * 稼働記録の操作（app/Actions の StartWork・EndWork・AddWorkRecord・CloseWorkRecord・CorrectWorkRecord）と稼働報告の提出（SubmitWorkReport）が、
 * 稼働記録と稼働報告の規則（work-record-and-report-design.md「3.1」「3.2」「3.6」「5.4」、open-questions.md「2.1」「2.2」「7.15」〜「7.17」）に反したときの例外。文は、反した規則ごとに違う日本語の文で、画面にそのまま出せる。
 * 投げたとき DB は何も変わっていない
 */
final class WorkRecordRuleViolationException extends DomainException {}
