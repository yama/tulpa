<?php

namespace App\Models;

use App\Enums\EngineerLeadMailType;
use App\Enums\EngineerLeadStatus;
use App\Enums\FirstContactMethod;
use App\Enums\InterviewReminderMode;
use App\Enums\InterviewSupplementSource;
use App\Enums\UserRole;
use Carbon\CarbonInterface;
use Database\Factories\EngineerLeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

// 見込みエンジニア（登録フォームから入った、正式登録の前の人）。同意の日時と示した文はサーバーが決め、担当者・初回連絡・状態・面談・
// 次のアクション期日は、エージェントとオーナーの操作だけが変えるので、一括代入の対象にしない（ExecPlan 028・029）。
// 面談と期日は、配列と JSON にも出さない（ログや応答に紛れないように。ExecPlan 029 U2）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property Carbon|null $consented_at
 * @property Carbon|null $first_contacted_at 空なら、初回連絡が未実施
 * @property FirstContactMethod|null $first_contact_method
 * @property EngineerLeadStatus|null $status 空なら、未判断
 * @property Carbon|null $interview_scheduled_at 面談の確定日時
 * @property Carbon|null $next_action_on 次のアクション期日
 * @property InterviewReminderMode $reminder_mode 面談のリマインダーの送り方
 */
#[Fillable(['name', 'email', 'residence', 'years_of_experience', 'skills', 'desired_work_style', 'profile_text'])]
#[Hidden(['interview_candidates', 'interview_scheduled_at', 'next_action_on', 'reminder_mode'])]
class EngineerLead extends Model
{
    /** @use HasFactory<EngineerLeadFactory> */
    use HasFactory;

    /** 本文のある補足の件数・そのうちリンクから届いた件数・いちばん新しい日時（withSupplementSummary() が足す列の名前。列は持たない） */
    private const SUPPLEMENT_COUNT = 'supplement_count';

    private const LINKED_SUPPLEMENT_COUNT = 'linked_supplement_count';

    private const LATEST_SUPPLEMENT_AT = 'latest_supplement_at';

    /**
     * 作った直後の、読み直していないモデルにも値があるよう、列の既定と同じものを入れる
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['reminder_mode' => InterviewReminderMode::Agent->value];

    /**
     * この見込みから正式登録されたエンジニア
     *
     * @return HasOne<Engineer, $this>
     */
    public function engineer(): HasOne
    {
        return $this->hasOne(Engineer::class);
    }

    /**
     * この見込みからの招待（登録も取り消しもされていないもの）
     *
     * @return HasOne<Invitation, $this>
     */
    public function invitation(): HasOne
    {
        return $this->hasOne(Invitation::class);
    }

    /**
     * 面談メモ（本文を消したものも含む。ExecPlan 029 U3）
     *
     * @return HasMany<InterviewNote, $this>
     */
    public function interviewNotes(): HasMany
    {
        return $this->hasMany(InterviewNote::class);
    }

    /**
     * 面談の補足。リンクから届いた文も含む（ExecPlan 034 U3、036 U1）。本人に出すときは writtenByEngineer() で絞る
     *
     * @return HasMany<InterviewSupplement, $this>
     */
    public function interviewSupplements(): HasMany
    {
        return $this->hasMany(InterviewSupplement::class);
    }

    /**
     * 正式登録の前に渡す、面談の補足を書くリンク（見込み1人に1つ。ExecPlan 036 U2）
     *
     * @return HasOne<InterviewSupplementLink, $this>
     */
    public function interviewSupplementLink(): HasOne
    {
        return $this->hasOne(InterviewSupplementLink::class);
    }

    /**
     * 登録フォームで添えられたファイル（スキルシートか職務経歴書。ExecPlan 031 U1）
     *
     * @return HasOne<EngineerLeadFile, $this>
     */
    public function file(): HasOne
    {
        return $this->hasOne(EngineerLeadFile::class);
    }

    /**
     * この見込みに結ぶメールの記録（ExecPlan 033 U1）
     *
     * @return HasMany<EngineerLeadMail, $this>
     */
    public function mails(): HasMany
    {
        return $this->hasMany(EngineerLeadMail::class);
    }

    /**
     * 面談のリマインダーの記録（作った順。ExecPlan 038 U4）
     *
     * @return HasMany<EngineerLeadMail, $this>
     */
    public function interviewReminders(): HasMany
    {
        return $this->mails()->whereIn('type', EngineerLeadMailType::interviewReminders())->orderBy('id');
    }

    /**
     * いちばん新しい、受付完了メールの記録（ExecPlan 033 U3）
     *
     * @return HasOne<EngineerLeadMail, $this>
     */
    public function latestAcknowledgement(): HasOne
    {
        return $this->hasOne(EngineerLeadMail::class)->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('type', EngineerLeadMailType::RegistrationAcknowledgement));
    }

    /**
     * 担当者（初回連絡を受け持つ、エージェントかオーナー）
     *
     * @return BelongsTo<User, $this>
     */
    public function assignedAgent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_agent_id');
    }

    /**
     * 担当者にできるロール（access-control-and-roles.md「6.10」）
     *
     * @return list<UserRole>
     */
    public static function assignableRoles(): array
    {
        return [UserRole::Agent, UserRole::Owner];
    }

    /**
     * この見込みの担当者にできる人。画面の選択肢と、送られた値の検査の両方で使う。無効のエージェントは除く（access-control-and-roles.md「6.14」）。
     * 今の担当者は、ロールが変わっても無効になっても含める（「未定」に見えて、保存で外れないように）
     *
     * @return Builder<User>
     */
    public function assignableAgents(): Builder
    {
        return User::query()->where(fn (Builder $query) => $query
            ->where(fn (Builder $selectable) => $selectable->whereIn('role', self::assignableRoles())->withoutDeactivatedAgents())
            ->orWhere('id', $this->assigned_agent_id));
    }

    /**
     * まだ連絡する人が要る見込みだけにする。正式登録済みの人と、見送りの人を除く（access-control-and-roles.md「6.14」）。未判断（空）と保留は残す
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function needingContactPerson(Builder $query): void
    {
        $query->whereDoesntHave('engineer')
            ->where(fn (Builder $status) => $status->whereNull('status')->orWhere('status', '!=', EngineerLeadStatus::NotPursued));
    }

    /**
     * 面談の確定日時がその日の人だけにする。正式登録済みの人と、見送りの人を除く（access-control-and-roles.md「6.20」。ExecPlan 038 U2）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function interviewOn(Builder $query, CarbonInterface $day): void
    {
        $query->needingContactPerson()
            ->where('interview_scheduled_at', '>=', $day->copy()->startOfDay())->where('interview_scheduled_at', '<', $day->copy()->addDay()->startOfDay());
    }

    /**
     * 初回連絡が未実施の人だけにする。正式登録済みの人と、期限の切れていない招待がある人は除く（ui-and-screen-design.md「3.2」）
     *
     * 状態が見送りか保留の人も除く。未判断（空）の人は、NOT IN だけでは落ちるので、空を先に許す（ExecPlan 029 U1）
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function awaitingFirstContact(Builder $query): void
    {
        $query->whereNull('first_contacted_at')->whereDoesntHave('engineer')
            ->whereDoesntHave('invitation', fn (Builder $invitation) => $invitation->unexpired());
        $query->where(fn (Builder $status) => $status->whereNull('status')->orWhereNotIn('status', EngineerLeadStatus::notContacting()));
    }

    /**
     * 本文のある補足の件数・そのうちリンクから届いた件数・いちばん新しい日時を、問い合わせに足す（ExecPlan 036 U5）。
     *
     * 見込みを読む1つの問い合わせで全部を読むので、間に補足が届いても消えても、値どうしが食い違わない。
     * 足した値は supplementCount()・linkedSupplementCount()・latestSupplementAt() で読む
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withSupplementSummary(Builder $query): void
    {
        $notErased = fn (Builder $supplements) => $supplements->scopes('notErased');
        $linked = fn (Builder $supplements) => $supplements->where('source', InterviewSupplementSource::Link)->scopes('notErased');

        $query
            ->withCount(['interviewSupplements as '.self::SUPPLEMENT_COUNT => $notErased, 'interviewSupplements as '.self::LINKED_SUPPLEMENT_COUNT => $linked])
            ->withMax(['interviewSupplements as '.self::LATEST_SUPPLEMENT_AT => $notErased], 'logged_at')
            ->withCasts([self::LATEST_SUPPLEMENT_AT => 'datetime']);
    }

    /**
     * 本文のある補足の件数（withSupplementSummary() で取り出した見込みだけ。取り出していなければ例外）
     */
    public function supplementCount(): int
    {
        return $this->summarizedCount(self::SUPPLEMENT_COUNT);
    }

    /**
     * 本文のある補足のうち、リンクから届いた件数（同上）
     */
    public function linkedSupplementCount(): int
    {
        return $this->summarizedCount(self::LINKED_SUPPLEMENT_COUNT);
    }

    /**
     * 本文のある補足の、いちばん新しい日時。無ければ null（同上）
     */
    public function latestSupplementAt(): ?Carbon
    {
        $latest = $this->getAttribute(self::LATEST_SUPPLEMENT_AT);

        return $latest instanceof Carbon ? $latest : null;
    }

    private function summarizedCount(string $column): int
    {
        $count = $this->getAttribute($column);

        return is_int($count) ? $count : throw new LogicException("見込み {$this->id} の補足の件数を取り出していない（withSupplementSummary() を使う）");
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'years_of_experience' => 'integer',
            'consented_at' => 'datetime',
            'first_contacted_at' => 'datetime',
            'first_contact_method' => FirstContactMethod::class,
            'status' => EngineerLeadStatus::class,
            'interview_scheduled_at' => 'datetime',
            'next_action_on' => 'date',
            'reminder_mode' => InterviewReminderMode::class,
        ];
    }
}
