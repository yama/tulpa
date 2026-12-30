<?php

// 127.0.0.1 だけで待つ、偽の SMTP サーバー（Tests\Support\FakeSmtpServer が別のプロセスで動かす）。メールはどこへも渡さない。
// 引数: 振る舞い、受け取った行を書くファイル。待ち始めたら、ポートの番号を標準出力へ出す

[, $mode, $log] = $argv + [1 => 'accept', 2 => ''];
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1)."\n";

// 殺されずに残っても、60秒で終わる
while (($client = @stream_socket_accept($server, 60)) !== false) {
    file_put_contents($log, "接続\n", FILE_APPEND);
    if ($mode === 'silent') {
        sleep(60);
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
        $inBody = $command === 'DATA';
        fwrite($client, match (true) {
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
