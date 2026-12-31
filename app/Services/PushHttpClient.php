<?php

namespace App\Services;

use App\Exceptions\PushNotDeliveredException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * 通知の配信先へ送る HTTP クライアント（ExecPlan 037 U4。access-control-and-roles.md「6.19」）。minishlink/web-push に渡して使う。
 *
 * - 時間の上限を付け、リダイレクトを追わない。証明書は、クライアントの既定のとおり検査する
 * - サーバーに HTTPS_PROXY が設定されていれば、それに従う（外へ直に出られない環境のため）。配信先との間は、プロキシを通しても暗号化されたまま
 * - 送ってよい配信先かは見ない。呼ぶ側（SendReturnNotice）が、直前に PushEndpoint で見る
 */
final class PushHttpClient implements ClientInterface
{
    /** 1台に待つ上限（秒）。つながるまで（暗号化の始まりを含む）と、全体 */
    private const CONNECT_TIMEOUT = 2;

    private const TIMEOUT = 5;

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        // 長さと宛先のホストは、通信のときに付く
        $headers = array_map(fn (array $values): string => implode(', ', $values), $request->withoutHeader('Host')->withoutHeader('Content-Length')->getHeaders());

        try {
            return Http::withHeaders($headers)
                ->withBody((string) $request->getBody(), $request->getHeaderLine('Content-Type'))
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->withoutRedirecting()
                ->send($request->getMethod(), (string) $request->getUri())
                ->toPsrResponse();
        } catch (ConnectionException|TransferException) {
            throw new PushNotDeliveredException;
        }
    }
}
