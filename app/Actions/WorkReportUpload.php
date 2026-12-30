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
use Throwable;

/**
 * 送られた現場指定のファイルのうち、拡張子と中身の両方で種類を確かめたもの（ExecPlan 022。hosting-and-operations-constraints.md「3.3」）。
 * check() だけが作るので、これを受け取る操作は、確かめていないファイルを保存しない。
 *
 * ブラウザが申告した種類は見ない。申告した名前は、表示する名前と、中身と突き合わせる拡張子にだけ使い、保存する場所には使わない
 */
final readonly class WorkReportUpload
{
    private function __construct(
        private UploadedFile $file,
        public string $name,
        public WorkReportFileType $type,
    ) {}

    /**
     * 種類を確かめる。受け付けない種類か、拡張子と中身が食い違えば null。PDF の中身は PHP の fileinfo が見分ける（UploadedFile::getMimeType()）
     *
     * @throws WorkReportFileMacroException Excel に、マクロの部品がある
     */
    public static function check(UploadedFile $file): ?self
    {
        $name = UploadedFileName::of($file);
        $type = WorkReportFileType::tryFrom(strtolower(pathinfo($name, PATHINFO_EXTENSION)));
        $isMatched = match ($type) {
            WorkReportFileType::Pdf => $file->getMimeType() === $type->mimeType(),
            WorkReportFileType::Xlsx => self::isWorkbook($file),
            null => false,
        };

        return $type !== null && $isMatched ? new self($file, $name, $type) : null;
    }

    /**
     * 中身が Excel のブックか。中の部品の名前で見分ける（fileinfo は、正しい Excel を見分けられないことがある。OfficePackage）。
     * クライアント担当者にそのまま渡すので、名前を .xlsx に変えたマクロ付きの Excel も見分ける（ExecPlan 025 U3）。中の部品を確かめられない Excel
     * （壊れた・暗号化した zip）は、マクロが無いと言えないので、ブックとしない。ほかの種類の文書の部品もあるものは、どちらが開くかが
     * 部品の名前だけでは決まらないので、ブックとしない
     *
     * @throws WorkReportFileMacroException マクロの部品がある
     */
    private static function isWorkbook(UploadedFile $file): bool
    {
        $package = OfficePackage::read($file->getPathname());

        if ($package === null || ! $package->isWorkbook()) {
            return false;
        }

        if ($package->hasWorkbookMacro()) {
            throw new WorkReportFileMacroException;
        }

        return true;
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
        $size = StoredFile::put(WorkReportFile::DISK, $stored->path, $this->file);

        if ($size !== $stored->size) {
            try {
                Log::error('現場指定のファイルを保存できなかった', ['path' => $stored->path, 'size' => $stored->size, 'stored_size' => $size]);
            } finally {
                // 記録に失敗しても、書きかけを残さない
                self::discard($stored);
            }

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
}
