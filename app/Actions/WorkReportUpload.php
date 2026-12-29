<?php

namespace App\Actions;

use App\Enums\WorkReportFileType;
use App\Exceptions\WorkReportFileMacroException;
use App\Exceptions\WorkReportFileNotStoredException;
use App\Models\WorkReportFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * 送られた現場指定のファイルのうち、拡張子と中身の両方で種類を確かめたもの（ExecPlan 022。hosting-and-operations-constraints.md「3.3」）。
 * check() だけが作るので、これを受け取る操作は、確かめていないファイルを保存しない。
 *
 * ブラウザが申告した種類は見ない。申告した名前は、表示する名前と、中身と突き合わせる拡張子にだけ使い、保存する場所には使わない
 */
final readonly class WorkReportUpload
{
    /** 表示する名前の文字数の上限（work_report_files.name の長さ） */
    private const NAME_MAX = 255;

    /** マクロの部品の名前（小文字）。VBA の本体と、Excel 4.0 のマクロのシートを入れるディレクトリ */
    private const VBA_PROJECT = 'xl/vbaproject.bin';

    private const MACRO_SHEETS = 'xl/macrosheets/';

    private function __construct(
        private UploadedFile $file,
        public string $name,
        public WorkReportFileType $type,
    ) {}

    /**
     * 種類を確かめる。受け付けない種類なら null。中身は PHP の fileinfo が見分ける（UploadedFile::getMimeType()）。
     * クライアント担当者にそのまま渡すので、名前を .xlsx に変えたマクロ付きの Excel も見分ける（ExecPlan 025 U3）。中の部品を確かめられない Excel
     * （壊れた・暗号化した zip）は、マクロが無いと言えないので、受け付けない種類とする
     *
     * @throws WorkReportFileMacroException Excel に、マクロの部品がある
     */
    public static function check(UploadedFile $file): ?self
    {
        $name = self::displayName($file->getClientOriginalName());
        $type = WorkReportFileType::detect(pathinfo($name, PATHINFO_EXTENSION), $file->getMimeType());

        if ($type === WorkReportFileType::Xlsx) {
            $parts = ZipPartNames::read($file->getPathname());

            if ($parts === null) {
                return null;
            }

            if (array_filter($parts, self::isMacro(...)) !== []) {
                throw new WorkReportFileMacroException;
            }
        }

        return $type === null ? null : new self($file, $name, $type);
    }

    /**
     * マクロの部品の名前か。大文字と小文字・区切りの向き・先頭の区切りの違いは、Excel が同じ部品として開きうるので、区別しない
     */
    private static function isMacro(string $part): bool
    {
        $name = ltrim(strtolower(str_replace('\\', '/', $part)), '/');

        return $name === self::VBA_PROJECT || (str_starts_with($name, self::MACRO_SHEETS) && $name !== self::MACRO_SHEETS);
    }

    /**
     * 非公開のディスクに、乱数の名前で保存し、送られた大きさのまま置けたかを確かめる。呼ぶ側が、保存した後に失敗したら discard() で消す。
     *
     * 置けなければ、書きかけを消し、場所と大きさだけをログに残す（送られた名前は個人の情報を含みうるので残さない）
     *
     * @return WorkReportFile 保存したファイルの情報（DB にはまだ入れていない）
     *
     * @throws WorkReportFileNotStoredException 保存できなかった（Laravel は、保存の失敗を例外でなく戻り値で返す）
     */
    public function store(): WorkReportFile
    {
        $stored = new WorkReportFile;
        $stored->name = $this->name;
        $stored->path = WorkReportFile::DIRECTORY.'/'.Str::random(40).'.'.$this->type->value;
        $stored->type = $this->type;
        $stored->size = max(0, (int) $this->file->getSize());
        $size = $this->write($stored->path);

        if ($size !== $stored->size) {
            Log::error('現場指定のファイルを保存できなかった', ['path' => $stored->path, 'size' => $stored->size, 'stored_size' => $size]);
            self::discard($stored);

            throw new WorkReportFileNotStoredException;
        }

        return $stored;
    }

    /**
     * 保存したファイルを消す。消せなければ、場所をログに残す（どこからも指されず、公開もされない）。
     * 別の失敗の後始末で呼ぶので、消すときの例外は投げず、元の失敗を隠さない
     */
    public static function discard(WorkReportFile $stored): void
    {
        try {
            $deleted = Storage::disk(WorkReportFile::DISK)->delete($stored->path);
        } catch (Throwable) {
            $deleted = false;
        }

        if (! $deleted) {
            Log::error('提出できなかった稼働報告のファイルを消せなかった', ['path' => $stored->path]);
        }
    }

    /**
     * 書いて、置かれた大きさを返す（書けなければ null）。容量が足りないときなどは、途中まで書いて成功を返すことがあるので、置かれたものを測る
     */
    private function write(string $path): ?int
    {
        try {
            $disk = Storage::disk(WorkReportFile::DISK);

            return $disk->putFileAs(dirname($path), $this->file, basename($path)) === false ? null : $disk->size($path);
        } catch (FilesystemException) {
            // ルート（ディスクを用意するとき）やその下のディレクトリを作れないときと、置いたものを測れないときは、戻り値でなく例外になる
            return null;
        }
    }

    /**
     * 表示する名前。文字として正しくない並びを置き換え、制御文字・改行・文字の向きを変える記号を除き、長ければ拡張子を残して縮める
     */
    private static function displayName(string $original): string
    {
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', mb_scrub($original, 'UTF-8'));

        if (mb_strlen($name) <= self::NAME_MAX) {
            return $name;
        }

        $extension = mb_substr('.'.pathinfo($name, PATHINFO_EXTENSION), 0, self::NAME_MAX);

        return mb_substr($name, 0, self::NAME_MAX - mb_strlen($extension)).$extension;
    }
}
