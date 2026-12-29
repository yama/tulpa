<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * 同梱の祝日の一覧（resources/data/japanese-holidays.csv）を読めない、または書式に合わないときの例外。
 * 行を飛ばして進むと営業日数が黙って増えるので、一覧の全体を使わずに失敗させる
 */
final class HolidayListException extends RuntimeException {}
