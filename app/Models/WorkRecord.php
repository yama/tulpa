<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\WorkRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

// 稼働記録。作業開始から作業終了までの1区間を1件にし、日の合計は区間の和（work-record-and-report-design.md「3.1」）。
// 稼働記録の操作（app/Actions）だけで作り変えるので、一括代入できる列を持たない（ExecPlan 013 U1）。
// start_time・end_time は日本時間の 'H:i:s' の文字列で、秒は 00。end_time が null なら作業中
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property Carbon $work_date
 */
#[Fillable([])]
class WorkRecord extends Model
{
    /** @use HasFactory<WorkRecordFactory> */
    use HasFactory;

    /** その日の終わり。作業終了の無い区間の終わりとみなす（23:59 の作業開始より後。'H:i:s' の文字列のまま比べる） */
    private const END_OF_DAY = '24:00:00';

    /**
     * 区間を記録した契約
     *
     * @return BelongsTo<Contract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    /**
     * 修正履歴（1回の修正で1件。直していない記録には無い）
     *
     * @return HasMany<WorkRecordRevision, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(WorkRecordRevision::class);
    }

    /**
     * $day（日本時間の日付。呼ぶ側が求めて渡す）の区間に絞る
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onDay(Builder $query, CarbonImmutable $day): void
    {
        $query->where('work_date', $day->toDateString());
    }

    /**
     * $month（日本時間の月の中の日付）の月の区間に絞る
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inMonth(Builder $query, CarbonImmutable $month): void
    {
        $query->whereBetween('work_date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()]);
    }

    /**
     * 作業中（作業終了の時刻が無い）の区間に絞る
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inProgress(Builder $query): void
    {
        $query->whereNull('end_time');
    }

    /**
     * そのエンジニアの契約の区間に絞る（エンジニアは列に持たず、契約から辿る）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ofEngineer(Builder $query, Engineer $engineer): void
    {
        $query->whereHas('contract', fn (Builder $contracts) => $contracts->where('engineer_id', $engineer->id));
    }

    /**
     * 年間カレンダーで印を付ける日の区間に絞り、日付だけを1日1行で読む（work-record-and-report-design.md「6.3」。ExecPlan 019 U2）。
     * 本人に見える契約（Contract::visibleToEngineer）の $year 年の区間で、作業終了の無い区間と契約の期間外になった区間も含む。
     * 0分の区間（誤って足した区間を0分に直したもの。同「3.6」）は除く
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function markedOnAnnualCalendar(Builder $query, Engineer $engineer, int $year): void
    {
        $query->select('work_date')
            ->distinct()
            ->whereHas('contract', fn (Builder $contracts) => $contracts->visibleToEngineer($engineer))
            ->whereBetween('work_date', ["{$year}-01-01", "{$year}-12-31"])
            ->where(fn (Builder $marked) => $marked->inProgress()->orWhereColumn('end_time', '<>', 'start_time'));
    }

    /**
     * 1件の記録の画面（閉じる・見る・直す）に要る分だけを、契約と一緒に読む（ExecPlan 015 U2・U3）。契約は、WorkRecordPolicy が見る列と、期間・案件名・クライアント名だけ
     * （単価などの条件は読まない）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withContractNames(Builder $query): void
    {
        $query->select(['id', 'contract_id', 'work_date', 'start_time', 'end_time'])
            ->with(['contract:id,project_id,engineer_id,contract_party_type,start_date,end_date', 'contract.project:id,client_id,title', 'contract.project.client:id,name']);
    }

    /**
     * 開始の順に並べる（同じ開始の時刻は作った順）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inStartOrder(Builder $query): void
    {
        $query->orderBy('start_time')->orderBy('id');
    }

    /**
     * 作業中か（作業終了の時刻が無い）
     */
    public function isInProgress(): bool
    {
        return $this->end_time === null;
    }

    /**
     * 作業開始 $startTime・作業終了 $endTime（'H:i:s'。null なら作業終了の無い区間）の区間と、時間が重なるか（work-record-and-report-design.md「3.7」）。
     * 端の時刻が同じだけの区間と、0 分の区間は重ならない。作業終了の無い区間は、その日の終わりまで続いているとみなす。
     * 時刻だけを比べるので、同じ契約の同じ日の区間どうしかは、呼ぶ側が絞る
     */
    public function overlaps(string $startTime, ?string $endTime): bool
    {
        $thisEnd = $this->end_time ?? self::END_OF_DAY;
        $otherEnd = $endTime ?? self::END_OF_DAY;

        return $this->start_time < $thisEnd && $startTime < $otherEnd
            && $this->start_time < $otherEnd && $startTime < $thisEnd;
    }

    /**
     * 区間の長さ（分）。作業中の区間は長さが決まらないので null（日の合計に数えない。ExecPlan 013 の Decision Log）
     */
    public function minutes(): ?int
    {
        return $this->end_time === null ? null : self::minuteOfDay($this->end_time) - self::minuteOfDay($this->start_time);
    }

    /**
     * 'H:i:s' の時刻の、0時0分からの分
     */
    private static function minuteOfDay(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_date' => 'date',
        ];
    }
}
