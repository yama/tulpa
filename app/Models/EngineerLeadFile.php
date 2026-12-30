<?php

namespace App\Models;

use App\Enums\EngineerLeadFileType;
use Database\Factories\EngineerLeadFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// 登録フォームで添えられた、スキルシートか職務経歴書のファイルの情報（ExecPlan 031 U1。access-control-and-roles.md「6.13」、data-model.md「3.1」）。
// 中身は非公開のディスクに置き、DB には表示する名前・場所・種類・大きさだけを持つ。1人の見込みに1件まで。見込みを消す操作（DeleteEngineerLead）が、
// ファイルと一緒に消す。一括代入できる列を持たない。名前（氏名を含みうる）と場所は、配列と JSON にも出さない
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property EngineerLeadFileType $type
 */
#[Fillable([])]
#[Hidden(['name', 'path'])]
class EngineerLeadFile extends Model
{
    /** @use HasFactory<EngineerLeadFileFactory> */
    use HasFactory;

    /** 置き場所のディスク（非公開。稼働報告のファイルと同じ） */
    public const DISK = WorkReportFile::DISK;

    /** ディスクの中のディレクトリ */
    public const DIRECTORY = 'engineer-lead-files';

    /** 1つの大きさの上限（5MB。Laravel の検査に合わせて、1024 バイトを1とする） */
    public const MAX_KILOBYTES = 5120;

    /** 全部の見込みの合計の上限（1GB。hosting-and-operations-constraints.md「3.3」） */
    public const TOTAL_MAX_KILOBYTES = 1048576;

    /** 作った日時は見込みと同じなので持たない */
    public $timestamps = false;

    /**
     * どの見込みのファイルか
     *
     * @return BelongsTo<EngineerLead, $this>
     */
    public function engineerLead(): BelongsTo
    {
        return $this->belongsTo(EngineerLead::class);
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => EngineerLeadFileType::class,
            // DB の設定によっては文字列で届く。取り出しが、置かれた大きさと型まで比べる
            'size' => 'integer',
        ];
    }
}
