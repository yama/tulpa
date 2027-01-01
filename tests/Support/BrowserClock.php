<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;

use function Pest\Laravel\travelTo;

/**
 * ブラウザテスト（tests/Browser/）の「今」を、決まった日時に固定する（ExecPlan 039 U6）。
 *
 * ログインのクッキーの期限は、固定した「今」から決まる。ふつうの長さ（120分）のままだと、本当の日付が固定した日を過ぎたときに期限が過去になり、
 * ブラウザがクッキーを捨ててログインが続かない。期限を十分長くして、いつ実行しても同じに動くようにする。
 * ブラウザの中の時計（JavaScript の Date）は変わらない
 */
final class BrowserClock
{
    /** ログインの続く長さ（分）。約100年 */
    private const LIFETIME = 60 * 24 * 365 * 100;

    /**
     * @param  string  $now  日本時間の日時（例: 2027-02-12 10:00）
     */
    public static function freeze(string $now): void
    {
        config(['session.lifetime' => self::LIFETIME]);
        travelTo(CarbonImmutable::parse($now, 'Asia/Tokyo'));
    }
}
