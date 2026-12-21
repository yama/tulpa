<?php

namespace App\Exceptions;

use DomainException;

/**
 * 契約の操作（app/Actions の登録・条件の変更・途中終了）が、契約の規則（project-contract-lifecycle.md「4.3」「4.4」）に
 * 反したときの例外。文は、反した規則ごとに違う日本語の文で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class ContractRuleViolationException extends DomainException {}
