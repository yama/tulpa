<?php

namespace Tests\Support;

/**
 * 登録を断る配信先の URL と、断ったときにログに残るホスト名（ExecPlan 037 U2 の受け入れ条件）。どの URL のパスとクエリにも「secret」を入れ、
 * ログや応答に残っていないかを、その語で見る
 */
final class PushEndpoints
{
    public const UNREADABLE = '（ホスト名を読めない）';

    /**
     * @return array<string, array{string, string}>
     */
    public static function refused(): array
    {
        $google = 'fcm.googleapis.com';

        return [
            'http' => ['http://fcm.googleapis.com/secret', $google],
            'ほかのスキーム' => ['ftp://fcm.googleapis.com/secret', self::UNREADABLE],
            '大文字のスキーム' => ['HTTPS://fcm.googleapis.com/secret', self::UNREADABLE],
            '別のポート' => ['https://fcm.googleapis.com:8443/secret', $google],
            '既定のポート' => ['https://fcm.googleapis.com:443/secret', $google],
            '空のポート' => ['https://fcm.googleapis.com:/secret', $google],
            '利用者名' => ['https://user@fcm.googleapis.com/secret', $google],
            '利用者名とパスワード' => ['https://secret:secret@fcm.googleapis.com/secret', $google],
            '空の利用者名' => ['https://@fcm.googleapis.com/secret', $google],
            '後ろに別の名前' => ['https://fcm.googleapis.com.evil.example/secret', 'fcm.googleapis.com.evil.example'],
            '前に別の名前（Google）' => ['https://evil.fcm.googleapis.com/secret', 'evil.fcm.googleapis.com'],
            '前に別の文字' => ['https://evilpush.apple.com/secret', 'evilpush.apple.com'],
            'Apple の後ろに別の名前' => ['https://push.apple.com.evil.example/secret', 'push.apple.com.evil.example'],
            'パスにだけ許した名前' => ['https://evil.example/https://fcm.googleapis.com/secret', 'evil.example'],
            'クエリにだけ許した名前' => ['https://evil.example?https://fcm.googleapis.com/secret', 'evil.example'],
            '自分' => ['https://127.0.0.1/secret', '127.0.0.1'],
            '自分（IPv6）' => ['https://[::1]/secret', self::UNREADABLE],
            'クラウドの内側' => ['https://169.254.169.254/secret', '169.254.169.254'],
            'Firefox' => ['https://updates.push.services.mozilla.com/secret', 'updates.push.services.mozilla.com'],
            'Edge' => ['https://wns2-am3p.notify.windows.com/w/?token=secret', 'wns2-am3p.notify.windows.com'],
            'Apple の下でない' => ['https://push.apple.com/secret', 'push.apple.com'],
            'Apple の空の名前' => ['https://.push.apple.com/secret', '.push.apple.com'],
            'Apple の続いた点' => ['https://a..push.apple.com/secret', 'a..push.apple.com'],
            '末尾のドット' => ['https://fcm.googleapis.com./secret', 'fcm.googleapis.com.'],
            'ホストの % エンコード' => ['https://fcm%2Egoogleapis.com/secret', self::UNREADABLE],
            '大文字' => ['https://FCM.googleapis.com/secret', $google],
            '全角の点' => ['https://fcm．googleapis.com/secret', self::UNREADABLE],
            '断片' => ['https://fcm.googleapis.com/secret#secret', $google],
            'ホストの後の断片' => ['https://evil.example#@fcm.googleapis.com/secret', 'evil.example'],
            'パスの \\' => ['https://fcm.googleapis.com/secret\\x', $google],
            'ホストの後の \\' => ['https://evil.example\\@fcm.googleapis.com/secret', 'evil.example'],
            'スラッシュの代わりの \\' => ['https:\\\\fcm.googleapis.com\\secret', self::UNREADABLE],
            '前の空白' => [' https://fcm.googleapis.com/secret', self::UNREADABLE],
            '後ろの空白' => ['https://fcm.googleapis.com/secret ', $google],
            '後ろの改行' => ["https://fcm.googleapis.com/secret\n", $google],
            '途中の改行' => ["https://fcm.googleapis.com/x\r\nHost: secret", $google],
            'ホストの中の改行' => ["https://fcm.goo\ngleapis.com/secret", self::UNREADABLE],
            'ヌル文字' => ["https://fcm.googleapis.com/secret\0", $google],
            'タブ' => ["https://fcm.googleapis.com/\tsecret", $google],
            'ASCII でない文字' => ['https://fcm.googleapis.com/secret鍵', $google],
            '半端な %' => ['https://fcm.googleapis.com/secret%2', $google],
            '上のディレクトリ' => ['https://fcm.googleapis.com/a/../secret', $google],
            '% で書いた上のディレクトリ' => ['https://fcm.googleapis.com/secret/%2e%2E', $google],
            'パスが無い' => ['https://fcm.googleapis.com', $google],
            'パスの無いクエリ' => ['https://fcm.googleapis.com?secret', $google],
            '空のクエリ' => ['https://fcm.googleapis.com/secret?', $google],
            '2049文字' => [str_pad('https://fcm.googleapis.com/secret', 2049, 'x'), $google],
            '空' => ['', self::UNREADABLE],
        ];
    }
}
