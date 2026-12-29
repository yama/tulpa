<?php

namespace Tests\Support;

use App\View\OneTimeForm;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * エンジニアの招待の画面の、1回だけ受け付ける印を読む（ExecPlan 023 U2）
 */
final class InviteForm
{
    /**
     * 開いた画面の印（送る値の形）
     *
     * @param  TestResponse<Response>  $page
     * @return array<string, string>
     */
    public static function key(TestResponse $page): array
    {
        $pattern = '/<input type="hidden" name="'.OneTimeForm::FIELD.'" value="([^"]+)">/';
        if (preg_match($pattern, (string) $page->getContent(), $matches) !== 1) {
            throw new RuntimeException('招待の画面に、1回だけ受け付ける印が無い');
        }

        return [OneTimeForm::FIELD => $matches[1]];
    }
}
