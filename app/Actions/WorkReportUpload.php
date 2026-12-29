<?php

namespace App\Actions;

use App\Enums\WorkReportFileType;
use App\Models\WorkReportFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * 送られた現場指定のファイルのうち、拡張子と中身の両方で種類を確かめたもの（ExecPlan 022 U1。hosting-and-operations-constraints.md「3.3」）。
 * check() だけが作るので、これを受け取る操作は、確かめていないファイルを保存しない。
 *
 * ブラウザが申告した種類は見ない。申告した名前は、表示する名前と、中身と突き合わせる拡張子にだけ使い、保存する場所には使わない
 */
final readonly class WorkReportUpload
{
    /** 表示する名前の文字数の上限（work_report_files.name の長さ） */
    private const NAME_MAX = 255;

    private function __construct(
        private UploadedFile $file,
        public string $name,
        public WorkReportFileType $type,
    ) {}

    /**
     * 種類を確かめる。受け付けない種類なら null。中身は PHP の fileinfo が見分ける（UploadedFile::getMimeType()）
     */
    public static function check(UploadedFile $file): ?self
    {
        $name = self::displayName($file->getClientOriginalName());
        $type = WorkReportFileType::detect(pathinfo($name, PATHINFO_EXTENSION), $file->getMimeType());

        return $type === null ? null : new self($file, $name, $type);
    }

    /**
     * 非公開のディスクに、乱数の名前で保存する。呼ぶ側が、保存した後に失敗したら discard() で消す
     *
     * @return WorkReportFile 保存したファイルの情報（DB にはまだ入れていない）
     *
     * @throws RuntimeException 保存できなかった（Laravel は、保存の失敗を例外でなく戻り値で返す）
     */
    public function store(): WorkReportFile
    {
        $size = $this->file->getSize();

        if (! is_int($size) || $size < 0) {
            throw new RuntimeException('送られた現場指定のファイルの大きさを読めなかった');
        }

        $path = Storage::disk(WorkReportFile::DISK)->putFileAs(WorkReportFile::DIRECTORY, $this->file, Str::random(40).'.'.$this->type->value);

        if (! is_string($path)) {
            throw new RuntimeException('現場指定のファイルを保存できなかった');
        }

        $stored = new WorkReportFile;
        $stored->name = $this->name;
        $stored->path = $path;
        $stored->type = $this->type;
        $stored->size = $size;

        return $stored;
    }

    /**
     * 保存したファイルを消す。消せなければ、場所をログに残す（どこからも指されず、公開もされない）
     */
    public static function discard(WorkReportFile $stored): void
    {
        if (! Storage::disk(WorkReportFile::DISK)->delete($stored->path)) {
            Log::error('提出できなかった稼働報告のファイルを消せなかった', ['path' => $stored->path]);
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
