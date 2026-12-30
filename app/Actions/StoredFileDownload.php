<?php

namespace App\Actions;

use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 非公開のディスクに保存したファイルを取り出す応答（hosting-and-operations-constraints.md「3.3」）。稼働報告のファイル（ExecPlan 022 U3）と、
 * 登録フォームの添付（ExecPlan 031 U1）が使う。見てよい人かは、呼ぶ側が先に確かめる。
 *
 * ブラウザの中で開かせず、必ず保存させる。種類は保存したときに確かめたものを返し、ブラウザに推測させない。
 * 途中のキャッシュにも端末にも残させない指定（private と no-store）は、ルートのグループが付ける（routes/web.php）
 */
final class StoredFileDownload
{
    /**
     * @param  string  $name  保存する名前（送られた名前）
     * @param  string  $fallbackName  全角の名前を読めない古い環境に渡す名前（半角だけ）。名前を変換すると「／」が「/」になり、例外になる
     * @return StreamedResponse|null 保存した場所から、保存したときの大きさのまま読めなければ null。記録と応答は、呼ぶ側が決める
     */
    public static function response(string $disk, #[SensitiveParameter] string $path, int $size, string $mimeType, #[SensitiveParameter] string $name, string $fallbackName): ?StreamedResponse
    {
        // 応答を始める前に開き、保存したときの大きさのままかを確かめる。送り始めてからでは、開けなくても途中で切れていても、成功の応答になってしまう。
        // Content-Length は付けない（サーバーが圧縮する設定だと、値がずれる）
        try {
            $stream = Storage::disk($disk)->readStream($path);
        } catch (FilesystemException) {
            // 置き場所のルートを用意できないときは、戻り値でなく例外になる
            return null;
        }

        if ($stream === null || (fstat($stream)['size'] ?? null) !== $size) {
            return null;
        }

        return new StreamedResponse(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, headers: [
            'Content-Type' => $mimeType,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, str_replace(['/', '\\'], '_', $name), $fallbackName),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
