<?php

namespace App\Models;

use App\Enums\EngineerLeadMailType;
use App\Enums\EngineerLeadStatus;
use App\Enums\FirstContactMethod;
use App\Enums\InterviewReminderMode;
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
     * 正式登録した本人が書いた、面談の補足（ExecPlan 034 U3）
     *
     * @return HasMany<InterviewSupplement, $this>
     */
    public function interviewSupplements(): HasMany
    {
        return $this->hasMany(InterviewSupplement::class);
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
