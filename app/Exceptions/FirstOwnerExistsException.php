<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * 順番が来たとき、オーナーが既にいた（ExecPlan 043）。コマンドは文を出し、画面は文を使わず 404 にする
 */
final class FirstOwnerExistsException extends ValidationException {}
