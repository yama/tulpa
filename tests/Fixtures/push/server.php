<?php

// 偽の配信先（ExecPlan 037 U4）。tests/Support/FakePushServer.php が別のプロセスで動かす。127.0.0.1 だけで待ち受け、受けた要求を1行ずつ記録し、
// replies.json のとおりに返す。応答の番号が 0 なら、相手が諦めて切るまで黙っている

$directory = $argv[1] ?? throw new RuntimeException('作業の場所が無い');
$server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(['ssl' => ['local_cert' => "{$directory}/server.pem"]]));
if ($server === false) {
    throw new RuntimeException('待ち受けを始められない');
}
file_put_contents("{$directory}/port.tmp", (string) parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT));
rename("{$directory}/port.tmp", "{$directory}/port");

// テストが途中で止められても、作業の場所が消えれば終わる
while (is_dir($directory)) {
    $connection = @stream_socket_accept($server, 30);
    if ($connection === false || @stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        continue;
    }
    $head = '';
    while (! str_ends_with($head, "\r\n\r\n") && ($line = fgets($connection)) !== false) {
        $head .= $line;
    }
    if ($head === '') {
        // 1バイトも送らずに切った相手は、要求と数えない。curl は、版によって、握手を終えてから証明書を断って切る（8.18 で確かめた。8.5 と 8.14 は握手の途中で切る）
        fclose($connection);

        continue;
    }
    $length = preg_match('/^content-length: (\d+)/mi', $head, $matches) === 1 ? (int) $matches[1] : 0;
    $body = $length > 0 ? (string) stream_get_contents($connection, $length) : '';
    file_put_contents("{$directory}/requests", json_encode([$head, base64_encode($body)], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);

    $reply = json_decode((string) file_get_contents("{$directory}/reply.json"), true, 4, JSON_THROW_ON_ERROR);
    if (! is_array($reply) || ! is_int($reply['status'] ?? null) || $reply['status'] === 0) {
        while (! feof($connection) && fread($connection, 1024) !== false) {
            // 相手が切るのを待つ
        }
    } else {
        $text = is_string($reply['body'] ?? null) ? $reply['body'] : '';
        $location = is_string($reply['location'] ?? null) ? "Location: {$reply['location']}\r\n" : '';
        fwrite($connection, "HTTP/1.1 {$reply['status']} Fake\r\n{$location}Content-Length: ".strlen($text)."\r\nConnection: close\r\n\r\n{$text}");
    }
    fclose($connection);
}
