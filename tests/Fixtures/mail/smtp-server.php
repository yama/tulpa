<?php

// 127.0.0.1 だけで待つ、偽の SMTP サーバー（Tests\Support\FakeSmtpServer が別のプロセスで動かす）。メールはどこへも渡さない。
// 引数: 振る舞い、受け取った行を書くファイル、証明書と鍵のファイル、暗号化のしかた。待ち始めたら、ポートの番号を標準出力へ出す
// 暗号化のしかた: starttls（EHLO の答えで申し出る）、none（申し出ない）、refuse（申し出るのに断る）、hang（受けた後に黙る）、no-ehlo（EHLO を知らない）、busy（混雑で EHLO を断る）、implicit（つないだ直後から）

[, $mode, $log, $certificate, $encryption] = $argv + [1 => 'accept', 2 => '', 3 => '', 4 => 'starttls'];
$encrypt = function ($client) use ($certificate): bool {
    if (! is_resource($client)) {
        return false;
    }
    stream_context_set_option($client, 'ssl', 'local_cert', $certificate);

    return @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
};
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1)."\n";

$connections = 0;
// 殺されずに残っても、60秒で終わる
while (($client = @stream_socket_accept($server, 60)) !== false) {
    file_put_contents($log, "接続\n", FILE_APPEND);
    $connections++;
    if ($mode === 'silent') {
        sleep(60);
    }
    if ($encrypted = $encryption === 'implicit') {
        if (! $encrypt($client)) {
            file_put_contents($log, "暗号化できない\n", FILE_APPEND);
            fclose($client);

            continue;
        }
        file_put_contents($log, "暗号化した\n", FILE_APPEND);
    }
    fwrite($client, "220 fake.example.com ESMTP\r\n");
    $inBody = false;
    while (($line = fgets($client)) !== false) {
        file_put_contents($log, $line, FILE_APPEND);
        $command = strtoupper(substr($line, 0, 4));
        if ($inBody) {
            if ($line === ".\r\n") {
                $inBody = false;
                fwrite($client, "250 OK\r\n");
            }

            continue;
        }
        if (($mode === 'hang-ehlo' && $command === 'EHLO') || ($mode === 'hang-mail' && $command === 'MAIL')) {
            sleep(60);
        }
        if ($mode === 'hang-first' && $command === 'MAIL' && $connections === 1) {
            // 相手があきらめて切るまで黙り、次の接続には答える
            while (fgets($client) !== false) {
                continue;
            }
            break;
        }
        if ($command === 'STAR') {
            if ($encryption === 'hang') {
                sleep(60);
            }
            fwrite($client, $encryption === 'refuse' ? "454 4.7.0 TLS not available\r\n" : "220 go\r\n");
            if ($encryption === 'starttls') {
                $encrypted = $encrypt($client);
                file_put_contents($log, $encrypted ? "暗号化した\n" : "暗号化できない\n", FILE_APPEND);
                if (! $encrypted) {
                    break;
                }
            }

            continue;
        }
        $inBody = $command === 'DATA';
        fwrite($client, match (true) {
            $command === 'EHLO' && $encryption === 'no-ehlo' => "502 unknown command\r\n",
            $command === 'EHLO' && $encryption === 'busy' => "421 busy\r\n",
            // 暗号化する前から認証を申し出る（それでも送ってこないことを見る）
            $command === 'EHLO' && ! $encrypted && $encryption !== 'none' => "250-fake.example.com\r\n250-AUTH PLAIN\r\n250 STARTTLS\r\n",
            $command === 'EHLO' && $encryption === 'none' => "250-fake.example.com\r\n250 AUTH PLAIN\r\n",
            $command === 'EHLO' && $mode === 'auth' => "250-fake.example.com\r\n250 AUTH PLAIN\r\n",
            // 受け取った認証の値を、そのままと、読める形の両方で返す
            $command === 'AUTH' => '535 denied '.trim(substr($line, 11)).' '.str_replace("\0", ' ', (string) base64_decode(substr($line, 11)))."\e[2J\r\n",
            $command === 'RCPT' && $mode === 'reject' => "550 5.1.1 User unknown\r\n",
            $command === 'DATA' => "354 go\r\n",
            $command === 'QUIT' => "221 bye\r\n",
            default => "250 OK\r\n",
        });
    }
    fclose($client);
}
