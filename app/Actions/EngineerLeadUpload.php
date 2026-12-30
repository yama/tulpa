<?php

namespace App\Actions;

use App\Enums\EngineerLeadFileType;
use App\Exceptions\EngineerLeadFileNotStoredException;
use App\Models\EngineerLeadFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/**
 * 登録フォームに添えられたファイル（ExecPlan 031 U2。access-control-and-roles.md「6.13」、hosting-and-operations-constraints.md「3.3」）。
 * 種類・大きさ・名前を確かめたものだけから作る。確かめるのは入力の検査（U3 で作る）で、ここと登録の操作（RegisterEngineerLead）は、種類を確かめ直さない
 */
final readonly class EngineerLeadUpload
{
    /** 大きさ（バイト） */
    private int $size;

    /**
     * @param  string  $name  表示と取り出しに使う名前。保存する場所には使わない
     */
    public function __construct(private UploadedFile $file, #[SensitiveParameter] private string $name, private EngineerLeadFileType $type)
    {
        $this->size = max(0, (int) $file->getSize());

        // 合計の上限は、1つがこの大きさまでであることを前提にする（RegisterEngineerLead::hasReachedFileTotalLimit()）
        if ($this->size > EngineerLeadFile::MAX_KILOBYTES * 1024) {
            throw new LogicException('上限を超える大きさのファイルを、検査を通さずに渡した');
        }
    }

    /**
     * 非公開のディスクに、乱数の名前で保存し、送られた大きさのまま置けたかを確かめる。呼ぶ側が、登録できなければ discard() で消す。
     * 置けなければ、書きかけを消し、場所と大きさだけをログに残す（送られた名前は氏名を含みうるので残さない）
     *
     * @return EngineerLeadFile 保存したファイルの情報（DB にはまだ入れていない）
     *
     * @throws EngineerLeadFileNotStoredException
     */
    public function store(): EngineerLeadFile
    {
        $stored = new EngineerLeadFile;
        $stored->name = $this->name;
        $stored->path = EngineerLeadFile::DIRECTORY.'/'.Str::random(40).'.'.$this->type->value;
        $stored->type = $this->type;
        $stored->size = $this->size;
        $size = StoredFile::put(EngineerLeadFile::DISK, $stored->path, $this->file);

        if ($size !== $this->size) {
            Log::error('登録フォームのファイルを保存できなかった', ['path' => $stored->path, 'size' => $this->size, 'stored_size' => $size]);
            self::discard($stored);

            throw new EngineerLeadFileNotStoredException;
        }

        return $stored;
    }

    /**
     * 登録できなかったファイルを消す。消せなければ、場所をログに残す（どこからも指されず、公開もされない）。
     * 別の失敗の後始末で呼ぶので、消すときの例外は投げず、元の失敗を隠さない
     */
    public static function discard(EngineerLeadFile $stored): void
    {
        if (! StoredFile::delete(EngineerLeadFile::DISK, $stored->path)) {
            Log::error('登録できなかった人のファイルを消せなかった', ['path' => $stored->path]);
        }
    }
}
