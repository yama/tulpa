<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * 最初のオーナーを作る順番を、待ち切れなかった（ExecPlan 043）。何も変えていない
 */
final class FirstOwnerBusyException extends ValidationException {}
