<?php

namespace App\Models;

use App\Enums\WorkReportFileType;
use Database\Factories\WorkReportFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

// 稼働報告に添えた現場指定のファイルの情報（data-model.md「3.3」「7.2」）。中身は非公開のディスクに置き、DB には表示する名前・場所・種類・大きさだけを持つ。
// 今の提出のファイルは報告（WorkReport）、提出ごとのファイルは履歴（WorkReportEvent）が指す。
// 提出の操作（SubmitWorkReportWithFile）だけが作り、作った後は変えない・消さない。一括代入できる列を持たない（ExecPlan 022 U1）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property WorkReportFileType $type
 */
#[Fillable([])]
class WorkReportFile extends Model
{
    /** @use HasFactory<WorkReportFileFactory> */
    use HasFactory;

    /** 置き場所のディスク。既定のディスクは .env で公開のものに変えられるので、非公開のものを名指しする（hosting-and-operations-constraints.md「3.3」） */
    public const DISK = 'local';

    /** ディスクの中のディレクトリ */
    public const DIRECTORY = 'work-report-files';

    /** 1つの大きさの上限（5MB。Laravel の検査に合わせて、1024 バイトを1とする） */
    public const MAX_KILOBYTES = 5120;

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WorkReportFileType::class,
            // DB の設定によっては文字列で届く。取り出しが、置かれた大きさと型まで比べる
            'size' => 'integer',
        ];
    }
}
